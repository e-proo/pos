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
import {TestPublisher} from '../test-publisher.mjs';
import {fixture,verifyFixture,builder,approver,publisher} from './fixtures.mjs';
import {LocalD1,LocalR2} from './local-adapter.mjs';
import {PublisherAuthority} from '../publisher-authority.mjs';
import {SqlStore,sha256,random} from '../core.mjs';
const exec=promisify(execFile),php=process.env.POS_TEST_PHP??'php';
for(const provider of ['SQLite','D1/R2'])test('actual pinned PHP trust, scoped pilot, promotion, separate authority and atomic withdrawal: '+provider,async()=>{
 const dir=await mkdtemp(join(tmpdir(),'pos-authority-test-'));let mf=null;
 try {
  await exec(php,[fileURLToPath(new URL('../../tools/acceptance/pos-publisher-authority-fixture.php',import.meta.url)),dir],{timeout:90000,maxBuffer:2*1024*1024});
  const read=n=>readFile(join(dir,n));const pins=JSON.parse(await read('pins.json')),now=()=>pins.now;
  let db,bucket;
  if(provider==='SQLite'){db=new LocalD1();bucket=new LocalR2();}
  else{
    mf=new Miniflare({workers:[{config:{name:'publisher-authority-test',compatibilityDate:'2026-12-01',manifest:{mainModule:'core.mjs',modulesRoot:new URL('../',import.meta.url).pathname,modules:Object.fromEntries(['core.mjs','support-admin.mjs','owner-admin.mjs'].map(n=>[n,{type:'esm',contents:readFileSync(new URL('../'+n,import.meta.url),'utf8')}]))},env:{POS_GATEWAY_MODE:{type:'text',value:'isolated-test'},POS_GATEWAY_ORIGIN:{type:'text',value:'https://updates.test'},DB:{type:'d1',id:'publisher-test'},PACKAGES:{type:'r2',name:'publisher-test'}}},dev:{rootPath:new URL('../',import.meta.url).pathname}}],logRequests:false,enableDevRegistry:false,telemetry:{enabled:false}});
    db=await mf.getD1Database('DB');bucket=await mf.getR2Bucket('PACKAGES');
    const schema=readFileSync(new URL('../schema.sql',import.meta.url),'utf8');await db.batch(schema.match(/CREATE TRIGGER[\s\S]*?END;|CREATE (?:TABLE|INDEX)[\s\S]*?;/g).map(s=>db.prepare(s)));
  }
  const store=new SqlStore(db);
  await store.run('INSERT INTO publisher_policy VALUES(1,?,?,?,?)',pins.review_pin,pins.owner_pin,pins.beta_root_pin,pins.stable_root_pin);
  const cfg={store,bucket,php,reviewPem:await read('review.pem'),ownerPem:await read('owner.pem'),betaRoot:await read('beta-root.json'),stableRoot:await read('stable-root.json'),now,mode:'isolated-test'};
  assert.throws(()=>new PublisherAuthority({...cfg,mode:'production'}));
  const fixturePublisher=new TestPublisher(store,bucket,verifyFixture,'isolated-test');
  const forged=await fixture(99,now());const fakeDigest=await fixturePublisher.draft(forged);
  await fixturePublisher.approve(forged.id,fakeDigest,approver,now());
  await assert.rejects(fixturePublisher.publish(forged.id,publisher,now()),/authoritative release required/);
  const authority=new PublisherAuthority(cfg),tokens={builder:random(),approver:random(),publisher:random()};
  for(const name of Object.keys(tokens))await store.run('INSERT INTO publisher_accounts VALUES(?,?,?,1,?)',name,name,await sha256(tokens[name]),now()+4000);
  for(const [id,channel] of [['customer-test-1','beta'],['customer-test-2','beta'],['stable-test','stable']])await store.run('INSERT INTO customers VALUES(?,1,?)',id,channel);
  const deviceToken=random(),OtherToken=random(),StableToken=random();
  for(const [dev,c,channel,token] of [['dev-a','customer-test-1','beta',deviceToken],['dev-b','customer-test-2','beta',OtherToken],['dev-c','stable-test','stable',StableToken]])await store.run('INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires) VALUES(?,?,?,?,1,0,?,?)',dev,c,await sha256(token),channel,now(),now()+4000);
  const b=async(channel)=>({ci:await read('ci.json'),decision:await read(channel+'-decision.json'),...(channel==='stable'?{beta:await read('beta-proof.json')}:{}),artifact:await read('artifact.zip'),catalog:await read(channel+'-catalog.json'),package:await read(channel+'-package.json'),archive:await read('release.zip'),manifest:await read('manifest.json'),buildEvidence:await read('build-evidence.json'),sbom:await read('sbom.cdx.json')});
  const beta=await b('beta'),stable=await b('stable');
  await assert.rejects(authority.draft(deviceToken,'beta',beta));
  await assert.rejects(authority.draft(tokens.publisher,'beta',beta));
  await assert.rejects(authority.draft(tokens.builder,'stable',stable),/Beta build/);
  await assert.rejects(authority.draft(tokens.builder,'beta',{...beta,archive:Buffer.from('changed')}));
  await assert.rejects(authority.draft(tokens.builder,'beta',{...beta,package:stable.package}));
  const wrongRoots=new PublisherAuthority({...cfg,betaRoot:cfg.stableRoot});
  await assert.rejects(wrongRoots.draft(tokens.builder,'beta',beta),/independent pin/);
  const d=await authority.draft(tokens.builder,'beta',beta);
  assert.equal(await store.current('beta','private',0,now(),'customer-test-1'),null);
  await assert.rejects(authority.publish(tokens.publisher,d.release));
  await assert.rejects(authority.approve(tokens.builder,d.release,d.digest));
  await assert.rejects(authority.approve(tokens.approver,d.release,'0'.repeat(64)));
  await authority.approve(tokens.approver,d.release,d.digest);
  await assert.rejects(authority.publish(tokens.approver,d.release));
  const concurrent=await Promise.allSettled([authority.publish(tokens.publisher,d.release),authority.publish(tokens.publisher,d.release)]);
  assert.equal(concurrent.filter(x=>x.status==='fulfilled').length,1);
  const release=await store.current('beta','private',0,now(),'customer-test-1');
  assert.equal(release.id,d.release);
  assert.equal(await store.current('beta','private',0,now(),'customer-test-2'),null);
  const a=await store.device(await sha256(deviceToken),now()),other=await store.device(await sha256(OtherToken),now());
  await assert.rejects(store.newGrant(release,'p0.zip',other,now()));
  const grant=await store.newGrant(release,'p0.zip',a,now());
  assert.ok(await store.grant(grant.id,await sha256(grant.secret),'private',now()));
  // Scope-only expansion preserves signed package envelope, so clients that
  // already observed this sequence can accept the new catalog.
  const expansion={...beta,catalog:await read('expand-catalog.json'),extension:await read('expand-extension.json'),priorCatalog:beta.catalog};
  const expanded=await authority.draft(tokens.builder,'beta',expansion);
  await assert.rejects(store.run('INSERT INTO release_pilot VALUES(?,?)',d.release,'customer-test-2'));
  await authority.approve(tokens.approver,expanded.release,expanded.digest);
  await authority.publish(tokens.publisher,expanded.release);
  assert.equal((await store.current('beta','private',0,now(),'customer-test-2')).id,expanded.release);
  assert.equal(await store.grant(grant.id,await sha256(grant.secret),'private',now()),null);
  const all=await store.current('beta','private',0,now(),'customer-test-1');
  const allGrant=await store.newGrant(all,'p0.zip',other,now());
  assert.ok(await store.grant(allGrant.id,await sha256(allGrant.secret),'private',now()));
  const next=await authority.draft(tokens.builder,'stable',stable);
  await authority.approve(tokens.approver,next.release,next.digest);
  if(provider==='SQLite'){
    // Restore an independent snapshot before promotion and prove withdrawal
    // prevents activation of an already approved Stable release.
    const {backup}=await import('node:sqlite');const path=join(dir,'authority.sqlite');await backup(db.db,path);
    const restored=new LocalD1(path,false),restoredStore=new SqlStore(restored),restoredBucket=new LocalR2();
    try{
      for(const f of await restoredStore.all('SELECT sha,bytes FROM blobs')){
        const object=await bucket.get('sha256/'+f.sha);const bytes=new Uint8Array(await new Response(object.body).arrayBuffer());
        assert.equal(bytes.length,f.bytes);assert.equal(await sha256(bytes),f.sha);await restoredBucket.put('sha256/'+f.sha,bytes,{sha256:f.sha,onlyIf:{etagDoesNotMatch:'*'}});
      }
      assert.deepEqual(await restoredStore.all('SELECT * FROM audit'),await store.all('SELECT * FROM audit'));
      const r=new PublisherAuthority({...cfg,store:restoredStore,bucket:restoredBucket});await r.withdraw(tokens.publisher,expanded.release);
      await assert.rejects(r.publish(tokens.publisher,next.release),/beta not published/);
      assert.equal(await restoredStore.grant(allGrant.id,await sha256(allGrant.secret),'private',now()),null);
    }finally{restored.db.close();}
  }
  await authority.publish(tokens.publisher,next.release);
  const stableRelease=await store.current('stable','private',0,now(),'stable-test');
  assert.equal(stableRelease.id,next.release);
  const stableDevice=await store.device(await sha256(StableToken),now());
  const sg=await store.newGrant(stableRelease,'p0.zip',stableDevice,now());
  assert.ok(await store.grant(sg.id,await sha256(sg.secret),'private',now()));
  const oldFiles=await store.files(expanded.release),newFiles=await store.files(next.release);
  assert.equal(oldFiles.find(x=>x.name==='p0.zip').sha,newFiles.find(x=>x.name==='p0.zip').sha);
  await authority.withdraw(tokens.publisher,expanded.release);
  assert.equal(await store.grant(allGrant.id,await sha256(allGrant.secret),'private',now()),null);
  assert.equal(await store.current('beta','private',0,now(),'customer-test-1'),null);
  await authority.withdraw(tokens.publisher,next.release);
  assert.equal(await store.grant(sg.id,await sha256(sg.secret),'private',now()),null);
  assert.equal(await store.current('stable','private',0,now(),'stable-test'),null);
  await assert.rejects(authority.draft(tokens.builder,'stable',stable),/Beta build/);
  const actions=await store.all("SELECT kind FROM audit WHERE kind='authority_publish'");
  assert.equal(actions.length,3);
 }finally{if(mf)await mf.dispose();await rm(dir,{recursive:true,force:true});}
});
