import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {Miniflare} from 'miniflare';
import {SqlStore,sha256,keyFor} from '../core.mjs';
import {TestPublisher} from '../test-publisher.mjs';
import {fixture,verifyFixture,approver,publisher,support} from './fixtures.mjs';

test('actual Workers runtime local D1/R2 bindings: schema, private grant, Range, R2 conditional and revoke',async()=>{
  const origin='https://updates.test';
  const mf=new Miniflare({workers:[{config:{
    name:'pos-gateway-test',compatibilityDate:'2026-12-01',
    manifest:{mainModule:'core.mjs',modulesRoot:new URL('../',import.meta.url).pathname,
      modules:Object.fromEntries(['core.mjs','support-admin.mjs','owner-admin.mjs'].map(n=>[n,{type:'esm',contents:readFileSync(new URL('../'+n,import.meta.url),'utf8')}]))},
    env:{POS_GATEWAY_MODE:{type:'text',value:'isolated-test'},POS_GATEWAY_ORIGIN:{type:'text',value:origin},
      DB:{type:'d1',id:'pos-gateway-test'},PACKAGES:{type:'r2',name:'pos-gateway-test'}}
    },dev:{rootPath:new URL('../',import.meta.url).pathname}}],logRequests:false,enableDevRegistry:false,telemetry:{enabled:false}});
  try {
    const db=await mf.getD1Database('DB'),r2=await mf.getR2Bucket('PACKAGES');
    const schema=readFileSync(new URL('../schema.sql',import.meta.url),'utf8');
    // D1 batch accepts complete SQL statements (including trigger bodies).
    const statements=schema.match(/CREATE TRIGGER[\s\S]*?END;|CREATE (?:TABLE|INDEX)[\s\S]*?;/g);
    await db.batch(statements.map(s=>db.prepare(s)));
    const store=new SqlStore(db),p=new TestPublisher(store,r2,verifyFixture,'isolated-test');
    const now=Math.floor(Date.now()/1000);
    const supportToken='d'.repeat(64);
    await store.run('INSERT INTO customers VALUES(?,?,?)','test-shop',1,'beta');
    await store.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','fixture-admin','test-shop',await sha256(supportToken),1,now+3600);
    const issue=await mf.dispatchFetch(origin+'/v1/support/activation',{method:'POST',headers:{Authorization:'Bearer '+supportToken,'Content-Type':'application/json'},body:JSON.stringify({customer:'test-shop',replace:null})});
    assert.equal(issue.status,201);const activation=await issue.json();let token='e'.repeat(64);
    const enroll=await mf.dispatchFetch(origin+'/v1/private/enroll',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({code:activation.code,credential_sha256:await sha256(token)})});
    assert.equal(enroll.status,201,await enroll.clone().text());const enrolled=await enroll.json();
    const replay=await mf.dispatchFetch(origin+'/v1/private/enroll',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({code:activation.code,credential_sha256:await sha256('f'.repeat(64))})});assert.equal(replay.status,401);
    const f=await fixture(1,now);
    const digest=await p.draft(f);await p.approve(f.id,digest,approver,now);await p.publish(f.id,publisher,now);
    const request=(route,options={})=>mf.dispatchFetch(origin+'/v1/'+route,options);
    const auth={Authorization:'Bearer '+token,'Content-Type':'application/json'};
    const g=await request('private/grants',{method:'POST',headers:auth,body:JSON.stringify({release:f.id,name:'p0.zip'})});
    assert.equal(g.status,201,await g.clone().text());const grant=await g.json();
    const route=new URL(grant.url).pathname.slice(4);
    const first=await request(route,{headers:{Authorization:grant.authorization,Range:'bytes=0-4'}});
    assert.equal(first.status,206,await first.clone().text());const start=Buffer.from(await first.arrayBuffer());
    const second=await request(route,{headers:{Authorization:grant.authorization,Range:'bytes=5-', 'If-Range':first.headers.get('ETag')}});
    assert.equal(second.status,206,await second.clone().text());
    assert.equal(await sha256(Buffer.concat([start,Buffer.from(await second.arrayBuffer())])),grant.sha256);
    const result=await r2.put(keyFor(grant.sha256),Buffer.from('wrong'),{sha256:await sha256('wrong'),onlyIf:{etagDoesNotMatch:'*'}});
    assert.equal(result,null);
    assert.equal((await r2.head(keyFor(grant.sha256))).size,grant.bytes);
    // Larger than the Worker 128 MiB memory ceiling: consume incremental
    // bytes through the real local R2 binding, not arrayBuffer() in Worker.
    const large=Buffer.alloc(204_415_156,0x5a);
    const big=await fixture(2,now,'private','beta',10000,large);
    const bigDigest=await p.draft(big);await p.approve(big.id,bigDigest,approver,now);await p.publish(big.id,publisher,now);
    const bigGrantResponse=await request('private/grants',{method:'POST',headers:auth,body:JSON.stringify({release:big.id,name:'p0.zip'})});
    assert.equal(bigGrantResponse.status,201);const bigGrant=await bigGrantResponse.json();
    const bigResponse=await request(new URL(bigGrant.url).pathname.slice(4),{headers:{Authorization:bigGrant.authorization}});
    assert.equal(bigResponse.status,200);
    // Count/hash incrementally; the actual response is never materialized by Worker.
    let total=0;const hash=createHash('sha256');for await(const chunk of bigResponse.body){total+=chunk.length;hash.update(chunk);}
    assert.equal(total,large.length);assert.equal(hash.digest('hex'),bigGrant.sha256);
    const rotated='f'.repeat(64);const rotation=await request('private/rotate',{method:'POST',headers:auth,body:JSON.stringify({credential_sha256:await sha256(rotated)})});assert.equal(rotation.status,200,await rotation.clone().text());
    assert.equal((await request(new URL(bigGrant.url).pathname.slice(4),{headers:{Authorization:bigGrant.authorization}})).status,404);
    const revoke=await request('support/revoke',{method:'POST',headers:{Authorization:'Bearer '+supportToken,'Content-Type':'application/json'},body:JSON.stringify({device:enrolled.device})});assert.equal(revoke.status,200);
    assert.equal((await request(route,{headers:{Authorization:grant.authorization}})).status,404);
    assert.equal((await request(new URL(bigGrant.url).pathname.slice(4),{headers:{Authorization:bigGrant.authorization}})).status,404);
    assert.equal((await request('private/check',{method:'POST',headers:auth,body:'{}'})).status,401);
    assert.equal((await request('public/check',{method:'POST',headers:{'Content-Type':'application/json'},body:'{"channel":"stable"}'})).status,200);
    assert.equal((await request('public/download/'+new URL(grant.url).pathname.split('/').at(-1),{headers:{Authorization:grant.authorization}})).status,404);
  }finally{await mf.dispose();}
});
