import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp,readFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {fileURLToPath} from 'node:url';
import {readFileSync} from 'node:fs';
import {Miniflare} from 'miniflare';
import {LocalD1,LocalR2} from './local-adapter.mjs';
import {PublisherAuthority} from '../publisher-authority.mjs';
import {SqlStore,sha256,random} from '../core.mjs';
const exec=promisify(execFile),php=process.env.POS_TEST_PHP??'php';
for(const provider of ['SQLite','D1/R2'])test('exact reviewed aggregate app and runtime, equal independent sequences, no scope leakage: '+provider,async()=>{
 const dir=await mkdtemp(join(tmpdir(),'pos-aggregate-'));let mf=null;
 try{
  await exec(php,[fileURLToPath(new URL('../../tools/acceptance/pos-publisher-authority-fixture.php',import.meta.url)),dir],{timeout:90000,maxBuffer:2*1024*1024});
  const read=n=>readFile(join(dir,n));const pins=JSON.parse(await read('pins.json')),now=()=>pins.now;
  let db,bucket;
  if(provider==='SQLite'){db=new LocalD1();bucket=new LocalR2();}
  else{
    mf=new Miniflare({workers:[{config:{name:'publisher-aggregate-test',compatibilityDate:'2026-12-01',manifest:{mainModule:'core.mjs',modulesRoot:new URL('../',import.meta.url).pathname,modules:Object.fromEntries(['core.mjs','support-admin.mjs','owner-admin.mjs'].map(n=>[n,{type:'esm',contents:readFileSync(new URL('../'+n,import.meta.url),'utf8')}]))},env:{POS_GATEWAY_MODE:{type:'text',value:'isolated-test'},POS_GATEWAY_ORIGIN:{type:'text',value:'https://updates.test'},DB:{type:'d1',id:'aggregate-test'},PACKAGES:{type:'r2',name:'aggregate-test'}}},dev:{rootPath:new URL('../',import.meta.url).pathname}}],logRequests:false,enableDevRegistry:false,telemetry:{enabled:false}});
    db=await mf.getD1Database('DB');bucket=await mf.getR2Bucket('PACKAGES');
    const schema=readFileSync(new URL('../schema.sql',import.meta.url),'utf8');await db.batch(schema.match(/CREATE TRIGGER[\s\S]*?END;|CREATE (?:TABLE|INDEX)[\s\S]*?;/g).map(x=>db.prepare(x)));
  }
  const store=new SqlStore(db);
  await store.run('INSERT INTO publisher_policy VALUES(1,?,?,?,?)',pins.review_pin,pins.owner_pin,pins.beta_root_pin,pins.stable_root_pin);
  const authority=new PublisherAuthority({store,bucket,php,reviewPem:await read('review.pem'),ownerPem:await read('owner.pem'),betaRoot:await read('beta-root.json'),stableRoot:await read('stable-root.json'),now,mode:'isolated-test'});
  const tokens={builder:random(),approver:random(),publisher:random()};
  for(const name of Object.keys(tokens))await store.run('INSERT INTO publisher_accounts VALUES(?,?,?,1,?)',name,name,await sha256(tokens[name]),now()+4000);
  const device1=random(),device2=random();
  for(const [id,device,secret] of [['customer-test-1','dev-1',device1],['customer-test-2','dev-2',device2]]){
    await store.run('INSERT INTO customers VALUES(?,1,?)',id,'beta');
    await store.run('INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires) VALUES(?,?,?,?,1,0,?,?)',device,id,await sha256(secret),'beta',now(),now()+4000);
  }
  const app={ci:await read('ci.json'),decision:await read('beta-decision.json'),artifact:await read('artifact.zip'),package:await read('beta-package.json'),archive:await read('release.zip'),manifest:await read('manifest.json'),buildEvidence:await read('build-evidence.json'),sbom:await read('sbom.cdx.json')};
  const runtime={ci:await read('runtime-ci.json'),decision:await read('runtime-decision.json'),artifact:await read('runtime-artifact.zip'),package:await read('runtime-package.json'),archive:await read('runtime-release.zip'),manifest:await read('runtime-manifest.json'),runtimeAcceptance:await read('runtime-runtime-acceptance.json')};
  const publish=async bundle=>{const d=await authority.draft(tokens.builder,'beta',bundle);await authority.approve(tokens.approver,d.release,d.digest);await authority.publish(tokens.publisher,d.release);return d;};
  const stable={catalog:await read('stable-aggregate-catalog.json'),entries:[{...app,decision:await read('stable-decision.json'),package:await read('stable-package.json'),beta:await read('beta-proof.json')},{...runtime,decision:await read('runtime-stable-decision.json'),package:await read('runtime-stable-package.json'),beta:await read('runtime-beta-proof.json')}]};
  const initial=await publish({...app,catalog:await read('beta-catalog.json')});
  // An app-only published Beta is not enough to promote a runtime.
  await assert.rejects(authority.draft(tokens.builder,'stable',stable),/Beta build/);
  const first=await store.current('beta','private',0,now(),'customer-test-1');
  const a=await store.device(await sha256(device1),now()),b=await store.device(await sha256(device2),now());
  const oldGrant=await store.newGrant(first,'p0.zip',a,now());
  const aggregate={catalog:await read('aggregate-catalog.json'),entries:[app,runtime]};
  await assert.rejects(authority.draft(tokens.builder,'beta',{...aggregate,entries:[app]}));
  await assert.rejects(authority.draft(tokens.builder,'beta',{...aggregate,entries:[runtime,app]}),/reviewed entry/);
  await assert.rejects(authority.draft(tokens.builder,'beta',{...aggregate,entries:[app,app]}),/reviewed entry/);
  await assert.rejects(authority.draft(tokens.builder,'beta',{...aggregate,entries:[app,{...runtime,runtimeAcceptance:Buffer.from('changed')}]}));
  const mixed={...aggregate,catalog:await read('mixed-scope-catalog.json'),entries:[app,{...runtime,decision:await read('runtime-other-decision.json'),package:await read('runtime-other-package.json')}]};
  await assert.rejects(authority.draft(tokens.builder,'beta',mixed),/mixed catalog scope/);
  const merged=await publish(aggregate);
  const head=await store.current('beta','private',0,now(),'customer-test-1');
  assert.equal(head.id,merged.release);assert.notEqual(head.id,initial.release);
  assert.equal(await store.current('beta','private',0,now(),'customer-test-2'),null);
  assert.equal(await store.grant(oldGrant.id,await sha256(oldGrant.secret),'private',now()),null);
  assert.deepEqual((await store.all('SELECT package_type,package_sequence FROM release_authority WHERE release_id=? ORDER BY entry_index',head.id)).map(x=>[x.package_type,x.package_sequence]),[['application',2],['runtime',2]]);
  assert.equal((await store.files(head.id)).length,7);
  for(const name of ['p0.zip','p1.zip']){
    await assert.rejects(store.newGrant(head,name,b,now()));
    const grant=await store.newGrant(head,name,a,now());assert.ok(await store.grant(grant.id,await sha256(grant.secret),'private',now()));
  }
  await assert.rejects(store.run('INSERT INTO release_pilot VALUES(?,?)',head.id,'customer-test-2'));
  for(const [entry,catalogName] of [[app,'omit-runtime-catalog.json'],[runtime,'omit-application-catalog.json']]){
    const omission=await authority.draft(tokens.builder,'beta',{...entry,catalog:await read(catalogName)});
    await authority.approve(tokens.approver,omission.release,omission.digest);
    await assert.rejects(authority.publish(tokens.publisher,omission.release),/publish denied/);
    assert.equal((await store.current('beta','private',0,now(),'customer-test-1')).id,merged.release);
  }

  const expanded={catalog:await read('aggregate-expand-catalog.json'),entries:[{...app,priorCount:2,priorCatalog:aggregate.catalog,extension:await read('aggregate-expand-application.json')},{...runtime,priorCount:2,priorCatalog:aggregate.catalog,extension:await read('aggregate-expand-runtime.json')}]};
  await assert.rejects(authority.draft(tokens.builder,'beta',{...expanded,entries:[expanded.entries[0],runtime]}),/mixed catalog scope/);
  const all=await publish(expanded);
  assert.equal((await store.current('beta','private',0,now(),'customer-test-2')).id,all.release);
  const allHead=await store.current('beta','private',0,now(),'customer-test-2');
  const g=await store.newGrant(allHead,'p1.zip',b,now());assert.ok(await store.grant(g.id,await sha256(g.secret),'private',now()));
  const stableDraft=await authority.draft(tokens.builder,'stable',stable);
  await authority.approve(tokens.approver,stableDraft.release,stableDraft.digest);
  await authority.publish(tokens.publisher,stableDraft.release);
  assert.equal((await store.files(stableDraft.release)).length,7);
  assert.equal((await store.current('stable','private',0,now(),'stable-customer')).id,stableDraft.release);
  await authority.withdraw(tokens.publisher,all.release);
  await assert.rejects(authority.draft(tokens.builder,'stable',stable),/Beta build/);
  assert.equal(await store.grant(g.id,await sha256(g.secret),'private',now()),null);
  assert.equal(await store.current('beta','private',0,now(),'customer-test-1'),null);
 }finally{if(mf)await mf.dispose();await rm(dir,{recursive:true,force:true});}
});
