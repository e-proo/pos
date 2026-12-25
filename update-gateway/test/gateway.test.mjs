import test from 'node:test';
import assert from 'node:assert/strict';
import {fixture,verifyFixture,builder,approver,publisher,support} from './fixtures.mjs';
import worker,{createGateway,SqlStore,R2Objects,sha256,keyFor} from '../core.mjs';
import {TestPublisher} from '../test-publisher.mjs';
import {LocalD1,LocalR2} from './local-adapter.mjs';
const base='https://updates.test';
async function setup(){
  const db=new LocalD1(),r2=new LocalR2(),store=new SqlStore(db);
  let now=1760000000;
  const p=new TestPublisher(store,r2,verifyFixture,'isolated-test'),objects=new R2Objects(r2);
  const gw=createGateway({store,objects,origin:base,now:()=>now,remoteIdentity:()=> 'test-network'});
  const send=(route,{token,method='POST',body={},range,ifRange,auth,origin=base}={})=>gw(new Request(origin+'/v1/'+route,{method,headers:{...(token?{Authorization:'Bearer '+token}:auth?{Authorization:auth}:{}),...(method==='POST'?{'Content-Type':'application/json'}:{}),...(range?{Range:range}:{}),...(ifRange?{'If-Range':ifRange}:{})},body:method==='POST'?JSON.stringify(body):undefined}));
  const device=await p.device({id:'d1',customer:'c1',channel:'beta',cohort:10,actor:support});
  const other=await p.device({id:'d2',customer:'c2',channel:'stable',cohort:9000,actor:support});
  const pilotOut=await p.device({id:'d3',customer:'c3',channel:'beta',cohort:9000,actor:support});
  const publish=async(f)=>{const d=await p.draft(f);await p.approve(f.id,d,approver,now);await p.publish(f.id,publisher,now);return d;};
  return {db,r2,store,p,send,device,other,pilotOut,publish,get now(){return now;},advance:n=>now+=n};
}
const check=async(s,route,opts,status)=>{const r=await s.send(route,opts);assert.equal(r.status,status);assert.equal(r.headers.get('Cache-Control'),'private, no-store');return r;};
const grant=async(s,f,token=s.device,visibility='private',name='p0.zip')=>(await check(s,visibility+'/grants',{token,body:{release:f.id,name,...(visibility==='public'?{channel:f.channel}:{})}},201)).json();
const dl=(g,opts={})=>({auth:g.authorization,method:'GET',...opts});
const path=g=>new URL(g.url).pathname.slice(4);
test('draft, approval binding, separate roles, private scoped read and byte-range resume',async()=>{
  const s=await setup(),f=await fixture(1,s.now,'private','beta',5000);
  const digest=await s.p.draft(f);
  assert.equal((await (await check(s,'private/check',{token:s.device},200)).json()).state,'no_eligible_release');
  await assert.rejects(s.p.publish(f.id,publisher,s.now));
  await assert.rejects(s.p.approve(f.id,digest,builder,s.now));
  await assert.rejects(s.p.approve(f.id,digest,{id:'build',role:'approver'},s.now));
  await assert.rejects(s.p.approve(f.id,'0'.repeat(64),approver,s.now));
  await s.p.approve(f.id,digest,approver,s.now);
  await assert.rejects(s.store.run('INSERT INTO release_files VALUES(?,?,?)',f.id,'extra.zip',(await s.store.files(f.id))[0].sha));
  await assert.rejects(s.p.publish(f.id,approver,s.now));
  await s.p.publish(f.id,publisher,s.now);
  await check(s,'private/check',{},401);
  await check(s,'private/check',{token:'1'.repeat(64)},401);
  await check(s,'private/check',{token:s.device,body:{channel:'stable'}},400);
  const result=await (await check(s,'private/check',{token:s.device},200)).json();
  assert.equal(result.release,f.id);assert.equal(result.files.length,4);
  for(const token of [s.other,s.pilotOut])assert.equal((await (await check(s,'private/check',{token},200)).json()).state,'no_eligible_release');
  await check(s,'private/grants',{token:s.other,body:{release:f.id,name:'p0.zip'}},404);
  await check(s,'private/grants',{token:s.device,body:{release:f.id,name:'../../private'}},400);
  await check(s,'private/grants',{token:s.device,body:{release:f.id,name:'https://evil.test'}},400);
  await check(s,'public/grants',{body:{channel:'beta',release:f.id,name:'p0.zip'}},400);
  await check(s,'public/grants',{body:{channel:'stable',release:f.id,name:'p0.zip'}},404);
  const g=await grant(s,f);
  assert.equal(g.url.startsWith(base),true);assert.ok(!g.url.includes(g.authorization.slice(7)));
  assert.equal(g.sha256,await sha256(f.packages[0].archive));
  await check(s,path(g),{method:'GET'},401);
  await check(s,path(g),{method:'GET',token:s.other},404);
  await check(s,path(g).replace('private','public'),dl(g),404);
  const p=await check(s,path(g),dl(g,{range:'bytes=0-6'}),206);
  const etag=p.headers.get('ETag');
  assert.equal(p.headers.get('Content-Range'),'bytes 0-6/'+g.bytes);
  const a=Buffer.from(await p.arrayBuffer());
  const b=Buffer.from(await (await check(s,path(g),dl(g,{range:'bytes=7-',ifRange:etag}),206)).arrayBuffer());
  assert.equal(await sha256(Buffer.concat([a,b])),g.sha256);
  const suffix=await check(s,path(g),dl(g,{range:'bytes=-3'}),206);
  assert.equal(Buffer.from(await suffix.arrayBuffer()).toString(),f.packages[0].archive.subarray(-3).toString());
  await check(s,path(g),dl(g,{range:'bytes=0-1,4-5'}),416);
  await check(s,path(g),dl(g,{range:'bytes=99999-'}),416);
  await check(s,path(g),dl(g,{range:'bytes=0-1',ifRange:'stale'}),200);
  s.advance(601);
  await check(s,path(g),dl(g),404);
  const fresh=await grant(s,f);assert.notEqual(fresh.authorization,g.authorization);assert.equal(fresh.sha256,g.sha256);
  await s.p.revokeDevice('d1',support,s.now);
  await check(s,path(fresh),dl(fresh),404);
  await check(s,'private/check',{token:s.device},401);
  const rows=JSON.stringify(await s.store.all('SELECT * FROM audit'));
  assert.ok(!rows.includes(g.authorization.slice(7)));assert.ok(!rows.includes(s.device));assert.ok(!rows.includes('test-network'));
});
test('public expressly approved, revision and withdrawal never fall back; bytes immutable',async()=>{
  const s=await setup(),p=await fixture(1,s.now),q=await fixture(2,s.now,'public','stable');
  await s.publish(p);await s.publish(q);
  const privateG=await grant(s,p),pub=await grant(s,q,null,'public');
  assert.equal((await (await check(s,'public/check',{body:{channel:'stable'}},200)).json()).release,q.id);
  await check(s,'public/check',{token:s.device,body:{channel:'stable'}},400);
  await check(s,'private/grants',{token:s.device,body:{release:q.id,name:'p0.zip'}},404);
  await check(s,path(pub),dl(pub),200);
  const f=await fixture(3,s.now);
  await s.publish(f);
  await check(s,path(privateG),dl(privateG),404);
  await s.p.withdraw(f.id,publisher,s.now);
  assert.equal((await (await check(s,'private/check',{token:s.device},200)).json()).state,'no_eligible_release');
  await check(s,'private/grants',{token:s.device,body:{release:p.id,name:'p0.zip'}},404);
  await s.p.withdraw(q.id,publisher,s.now);
  await check(s,path(pub),dl(pub),404);
  const {sha}=await s.p.put(p.packages[0].archive);
  assert.equal((await s.p.put(p.packages[0].archive)).sha,sha);
  assert.equal(await s.r2.put(keyFor(sha),Buffer.from('changed'),{sha256:await sha256('changed'),onlyIf:{etagDoesNotMatch:'*'}}),null);
  await assert.rejects(s.store.run('UPDATE blobs SET bytes=1 WHERE sha=?',sha));
  assert.equal((await s.r2.head(keyFor(sha))).size,p.packages[0].archive.length);
});
test('stale publication, wrong signature, wrong hash, mixed visibility and provider outage fail closed',async()=>{
  const s=await setup(),old=await fixture(1,s.now),fresh=await fixture(2,s.now);
  const digest=await s.p.draft(old);await s.p.approve(old.id,digest,approver,s.now);
  await s.publish(fresh);
  await assert.rejects(s.p.publish(old.id,publisher,s.now));
  const wrong=await fixture(3,s.now);wrong.packages[0].archive=Buffer.from('bad');await assert.rejects(s.p.draft(wrong));
  const changed=await fixture(4,s.now);changed.catalog=Buffer.from(changed.catalog.toString().replace(/"sig":"./,'"sig":"!'));await assert.rejects(s.p.draft(changed));
  const mixed=await fixture(5,s.now,'private','stable');mixed.visibility='public';await assert.rejects(s.p.draft(mixed));
  await assert.rejects(s.p.draft(await fixture(6,s.now,'public','beta')));
  const g=await grant(s,fresh);s.r2.breakObject(keyFor(g.sha256));
  const reply=await check(s,path(g),dl(g),503);assert.deepEqual(await reply.json(),{error:'object_unavailable'});
  s.advance(3601);assert.equal((await (await check(s,'private/check',{token:s.device},200)).json()).state,'no_eligible_release');
  assert.equal((await worker.fetch(new Request(base+'/v1/private/check'),{})).status,503);
});
test('strict methods, no query/token leakage, rate limits and invalid input',async()=>{
  const s=await setup(),f=await fixture(1,s.now);await s.publish(f);
  await check(s,'private/check?token='+s.device,{token:s.device},404);
  await check(s,'private/check',{token:s.device,origin:'https://evil.test'},404);
  await check(s,'private/check',{token:s.device,origin:'http://updates.test'},404);
  await check(s,'private/check',{token:s.device,method:'GET'},405);
  await check(s,'private/grants',{token:s.device,body:{release:f.id,name:'p0.zip',url:'http://127.0.0.1/'}},400);
  await check(s,'private/grants',{token:s.device,body:{release:f.id,name:'x'.repeat(5000)}},413);
  let limited=false;
  for(let i=0;i<65;i++){const r=await s.send('private/check',{token:s.device});if(r.status===429){assert.equal(r.headers.get('Retry-After'),'60');limited=true;break;}}
  assert.ok(limited);s.advance(61);await check(s,'private/check',{token:s.device},200);
  await s.p.cleanup(s.now);assert.equal((await s.store.one('SELECT count(*) AS n FROM blobs')).n,4);
});

test('independent fixture backup/restore matches immutable blobs and preserves withdrawal and device revocation',async()=>{
  const {backup}=await import('node:sqlite');
  const {mkdtemp,rm}=await import('node:fs/promises'); const {tmpdir}=await import('node:os');const {join}=await import('node:path');
  const folder=await mkdtemp(join(tmpdir(),'pos51-restore-'));let restored;
  try {
    const s=await setup();const f=await fixture(1,s.now),q=await fixture(2,s.now,'public','stable');
    await s.publish(f);await s.publish(q);const old=await grant(s,f);
    await s.p.withdraw(f.id,publisher,s.now);await s.p.revokeDevice('d1',support,s.now);
    const path=join(folder,'metadata.sqlite');await backup(s.db.db,path);
    restored=new LocalD1(path,false);const store=new SqlStore(restored),objects=new LocalR2();
    for(const {sha,bytes} of await store.all('SELECT * FROM blobs')){
      const o=await s.r2.get(keyFor(sha));const data=new Uint8Array(await new Response(o.body).arrayBuffer());
      assert.equal(data.byteLength,bytes);assert.equal(await sha256(data),sha);
      await objects.put(keyFor(sha),data,{sha256:sha,onlyIf:{etagDoesNotMatch:'*'}});
    }
    assert.equal((await store.one('PRAGMA integrity_check')).integrity_check,'ok');
    assert.equal(await store.device(await sha256(s.device)),null);
    assert.equal(await store.current('beta','private',0,s.now),null);
    assert.equal(await store.grant(new URL(old.url).pathname.split('/').at(-1),await sha256(old.authorization.slice(7)),'private',s.now),null);
    assert.equal((await store.current('stable','public',9999,s.now)).id,q.id);
    assert.deepEqual(await store.all('SELECT * FROM audit'),await s.store.all('SELECT * FROM audit'));
    s.db.db.close();
  } finally {restored?.db.close();await rm(folder,{recursive:true,force:true});}
});

test('credential rotation invalidates every previously issued grant; broken database denies access without object read',async()=>{
  const s=await setup(),f=await fixture(1,s.now);await s.publish(f);const g=await grant(s,f);
  const rotated='a'.repeat(64);
  await s.store.run('UPDATE devices SET credential_hash=? WHERE id=?',await sha256(rotated),'d1');
  await check(s,path(g),dl(g),404);await check(s,'private/check',{token:s.device},401);
  const g2=await grant(s,f,rotated);await check(s,path(g2),dl(g2),200);
  let reads=0;
  const bad=createGateway({store:{limit:async()=>{throw Error('sensitive internal db error');}},objects:{get:async()=>{reads++;}},origin:base,remoteIdentity:()=> 'test'});
  const r=await bad(new Request(g2.url,{headers:{Authorization:g2.authorization}}));
  assert.equal(r.status,503);assert.equal(await r.text(),'{"error":"gateway_unavailable"}');assert.equal(reads,0);
});
