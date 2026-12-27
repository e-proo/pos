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
for(const provider of ['SQLite','D1/R2'])test('exact reviewed aggregate app/runtime/manager, no manager omission or unauthorized promotion: '+provider,async()=>{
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
  const manager={ci:await read('manager-ci.json'),decision:await read('manager-decision.json'),artifact:await read('manager-artifact.zip'),package:await read('manager-package.json'),archive:await read('manager-release.zip'),manifest:await read('manager-manifest.json'),managerAcceptance:await read('manager-manager-acceptance.json')};
  const publish=async bundle=>{const d=await authority.draft(tokens.builder,'beta',bundle);await authority.approve(tokens.approver,d.release,d.digest);await authority.publish(tokens.publisher,d.release);return d;};
  const stable={catalog:await read('stable-triple-catalog.json'),entries:[{...app,decision:await read('stable-decision.json'),package:await read('stable-package.json'),beta:await read('beta-proof.json')},{...runtime,decision:await read('runtime-stable-decision.json'),package:await read('runtime-stable-package.json'),beta:await read('runtime-beta-proof.json')},{...manager,decision:await read('manager-stable-decision.json'),package:await read('manager-stable-package.json'),beta:await read('manager-beta-proof.json')}]};
  const old=await publish({catalog:await read('aggregate-catalog.json'),entries:[app,runtime]});
  await assert.rejects(authority.draft(tokens.builder,'stable',stable),/Beta build/);
  const triple={catalog:await read('triple-catalog.json'),entries:[app,runtime,manager]};
  await assert.rejects(authority.draft(tokens.builder,'beta',{...triple,entries:[app,runtime]}));
  await assert.rejects(authority.draft(tokens.builder,'beta',{...triple,entries:[app,runtime,{...manager,runtimeAcceptance:manager.managerAcceptance}]}),/ambiguous/);
  await assert.rejects(authority.draft(tokens.builder,'beta',{...triple,entries:[app,runtime,{...manager,managerAcceptance:Buffer.from('altered')}] }));
  const merged=await publish(triple);
  const head=await store.current('beta','private',0,now(),'customer-test-1');
  assert.equal(head.id,merged.release);assert.notEqual(head.id,old.release);
  assert.deepEqual((await store.all('SELECT package_type,package_sequence FROM release_authority WHERE release_id=? ORDER BY entry_index',head.id)).map(x=>[x.package_type,x.package_sequence]),[['application',2],['runtime',2],['manager',2]]);
  assert.equal((await store.files(head.id)).length,10);
  assert.equal(await store.current('beta','private',0,now(),'customer-test-2'),null);
  const a=await store.device(await sha256(device1),now()),b=await store.device(await sha256(device2),now());
  await assert.rejects(store.newGrant(head,'p2.zip',b,now()));
  const grant=await store.newGrant(head,'p2.zip',a,now());assert.ok(await store.grant(grant.id,await sha256(grant.secret),'private',now()));
  const omitted=await authority.draft(tokens.builder,'beta',{catalog:await read('omit-manager-catalog.json'),entries:[app,runtime]});
  await authority.approve(tokens.approver,omitted.release,omitted.digest);await assert.rejects(authority.publish(tokens.publisher,omitted.release),/publish denied/);
  assert.equal((await store.current('beta','private',0,now(),'customer-test-1')).id,merged.release);
  const stableDraft=await authority.draft(tokens.builder,'stable',stable);await authority.approve(tokens.approver,stableDraft.release,stableDraft.digest);await authority.publish(tokens.publisher,stableDraft.release);
  assert.equal((await store.files(stableDraft.release)).length,10);
  await authority.withdraw(tokens.publisher,merged.release);
  assert.equal(await store.grant(grant.id,await sha256(grant.secret),'private',now()),null);
  await assert.rejects(authority.draft(tokens.builder,'stable',stable),/Beta build/);
 }finally{if(mf)await mf.dispose();await rm(dir,{recursive:true,force:true});}
});
