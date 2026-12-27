import test from 'node:test';import assert from 'node:assert/strict';import {readFileSync} from 'node:fs';
import {createGateway,SqlStore,sha256} from '../core.mjs';import {LocalD1,LocalR2} from './local-adapter.mjs';
const origin='https://pos-staging.example.test',now=1800000000,own='a'.repeat(64),support='b'.repeat(64),publisher='c'.repeat(64),device='d'.repeat(64);
const req=(path,token=null,body=null,headers={})=>new Request(origin+path,{method:body===null?'GET':'POST',headers:{...(token?{Authorization:'Bearer '+token}:{}),...(body===null?{}:{'Content-Type':'application/json'}),...headers},...(body===null?{}:{body:JSON.stringify(body)})});
async function setup(ownerUI=true){
 const db=new LocalD1();db.db.exec(readFileSync(new URL('../provider-staging-schema.sql',import.meta.url),'utf8'));db.db.exec(readFileSync(new URL('../owner-admin-schema.sql',import.meta.url),'utf8'));const store=new SqlStore(db);
 await store.run('INSERT INTO publisher_policy VALUES(1,?,?,?,?)','1'.repeat(64),'2'.repeat(64),'3'.repeat(64),'4'.repeat(64));
 await store.run('INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)','5'.repeat(64),origin,'6'.repeat(64),'3'.repeat(64));
 await store.run('INSERT INTO customers VALUES(?,?,?)','stg-customer-first',1,'beta');
 await store.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','stg-support',null,await sha256(support),1,now+3600);
 await store.run('INSERT INTO publisher_accounts VALUES(?,?,?,?,?)','stg-publisher','publisher',await sha256(publisher),1,now+3600);
 await store.run("INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires) VALUES('device-first','stg-customer-first',?,'beta',1,0,?,?)",await sha256(device),now-1,now+3600);
 await store.run('INSERT INTO owner_admin_accounts VALUES(?,?,?,?,?)','stg-owner-first',await sha256(own),1,now-1,now+3600);
 return {db,store,fetch:createGateway({store,objects:new LocalR2(),origin,now:()=>now,remoteIdentity:()=> 'fixture-network',adminUI:true,ownerUI})};
}
test('owner is separate from support, publisher and device; explicitly enabled only',async()=>{
 const s=await setup(),p='/v1/owner/overview';
 for(const t of [null,support,publisher,device,'e'.repeat(64)])assert.equal((await s.fetch(req(p,t,{after:null}))).status,401);
 assert.equal((await s.fetch(req('/v1/support/overview',own,{customer:null,customer_after:null,device_after:null}))).status,401);
 const r=await s.fetch(req(p,own,{after:null}));assert.equal(r.status,200);const d=await r.json();assert.deepEqual(d.customers.items.map(x=>x.id),['stg-customer-first']);assert(!JSON.stringify(d).includes('credential_hash'));
 assert.match(await (await s.fetch(req('/admin'))).text(),/value="owner"/);
 const off=await setup(false);assert.equal((await off.fetch(req(p,own,{after:null}))).status,404);assert.doesNotMatch(await (await off.fetch(req('/admin'))).text(),/value="owner"/);
 assert.equal((await s.fetch(req(p,own,{after:null},{Origin:'https://other.example.test'}))).status,403);
});
test('owner creates beta customer idempotently, requires exact confirmation, audit immutable',async()=>{
 const s=await setup(),p='/v1/owner/customer-create',customer='stg-customer-new';
 assert.equal((await s.fetch(req(p,own,{customer,confirm:'CREATE wrong'}))).status,400);
 assert.equal((await s.fetch(req(p,own,{customer:'real-customer',confirm:'CREATE real-customer'}))).status,400);
 assert.equal((await s.fetch(req(p,own,{customer,confirm:'CREATE '+customer,channel:'stable'}))).status,400);
 const r=await s.fetch(req(p,own,{customer,confirm:'CREATE '+customer}));assert.equal(r.status,201);assert.equal((await r.json()).state,'customer_created');
 assert.equal((await s.store.one('SELECT channel FROM customers WHERE id=?',customer)).channel,'beta');
 assert.equal((await s.fetch(req(p,own,{customer,confirm:'CREATE '+customer}))).status,409);
 assert.equal((await s.store.one('SELECT count(*) n FROM owner_customer_audit')).n,1);
 await assert.rejects(s.store.run('DELETE FROM owner_customer_audit'));await assert.rejects(s.store.run("UPDATE owner_customer_audit SET action='enable'"));
});
test('customer suspension denies download/activation but never revokes devices or changes releases; enable explicit',async()=>{
 const s=await setup(),p='/v1/owner/customer-status',customer='stg-customer-first',status=(active,expected_active,confirm)=>({customer,active,expected_active,confirm});
 const base=await s.fetch(req('/v1/private/check',device,{}));assert.equal(base.status,200);
 assert.equal((await s.fetch(req(p,own,status(false,true,'SUSPEND wrong')))).status,400);
 const suspended=await s.fetch(req(p,own,status(false,true,'SUSPEND '+customer)));assert.equal(suspended.status,200);assert.equal((await suspended.json()).local_pos_unchanged,true);
 assert.equal((await s.store.one("SELECT active FROM devices WHERE id='device-first'")).active,1);
 assert.equal((await s.fetch(req('/v1/private/check',device,{}))).status,401);
 assert.equal((await s.fetch(req('/v1/support/activation',support,{customer,replace:null}))).status,404);
 assert.equal((await s.fetch(req(p,own,status(false,true,'SUSPEND '+customer)))).status,409);
 const enabled=await s.fetch(req(p,own,status(true,false,'ENABLE '+customer)));assert.equal(enabled.status,200);
 assert.equal((await s.fetch(req('/v1/private/check',device,{}))).status,200);
 assert.deepEqual((await s.store.all('SELECT action FROM owner_customer_audit ORDER BY id')).map(x=>x.action),['suspend','enable']);
});
test('owner credential collision/reuse rejected both directions and expiry denies writes',async()=>{
 const s=await setup();for(const t of [support,publisher,device])await assert.rejects(s.store.run('INSERT INTO owner_admin_accounts VALUES(?,?,?,?,?)','stg-owner-conflict',await sha256(t),1,now-1,now+3600));
 const h=await sha256(own);await assert.rejects(s.store.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','stg-support-conflict',null,h,1,now+3600));await assert.rejects(s.store.run('INSERT INTO publisher_accounts VALUES(?,?,?,?,?)','stg-publisher-conflict','builder',h,1,now+3600));
 const newer='f'.repeat(64);await s.store.run('UPDATE owner_admin_accounts SET credential_hash=? WHERE id=?',await sha256(newer),'stg-owner-first');await assert.rejects(s.store.run('UPDATE owner_admin_accounts SET credential_hash=? WHERE id=?',h,'stg-owner-first'));
 await assert.rejects(s.store.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','stg-support-old-owner',null,h,1,now+3600));
 assert.equal((await s.fetch(req('/v1/owner/overview',own,{after:null}))).status,401);
 await s.store.run("UPDATE owner_admin_accounts SET expires=? WHERE id='stg-owner-first'",now);
 assert.equal((await s.fetch(req('/v1/owner/customer-create',newer,{customer:'stg-customer-late',confirm:'CREATE stg-customer-late'}))).status,401);
});

test('guarded local owner provisioning generates independent tokens, supports inspect/rotation/disable without replay',async()=>{
 const {parseOwnerProvision,changeOwnerCredential}=await import('../owner-admin-provision.mjs');
 const stage='5'.repeat(64),id='stg-owner-new';
 assert.throws(()=>parseOwnerProvision(['config','create',id]));
 assert.throws(()=>parseOwnerProvision(['config','create','customer', '--confirm-stage',stage]));
 assert.throws(()=>parseOwnerProvision(['config','rotate',id,'nan','--confirm-stage',stage]));
 const s=await setup();
 const status=parseOwnerProvision(['config','status',id]),create=parseOwnerProvision(['config','create',id,'--confirm-stage',stage]);
 assert.equal((await changeOwnerCredential(s.store,status,now)).account,null);
 const a=await changeOwnerCredential(s.store,create,now);
 assert.match(a.token,/^[0-9a-f]{64}$/);assert.equal(a.expires,now+7200);
 assert.equal((await s.fetch(req('/v1/owner/overview',a.token,{after:null}))).status,200);
 await assert.rejects(changeOwnerCredential(s.store,create,now));
 const safe=await changeOwnerCredential(s.store,status,now);
 assert.equal(safe.account.issued_at,now);assert(!JSON.stringify(safe).includes(a.token));assert(!JSON.stringify(safe).includes('credential_hash'));
 const rotate=parseOwnerProvision(['config','rotate',id,String(now),'--confirm-stage',stage]);
 const b=await changeOwnerCredential(s.store,rotate,now+1);assert.notEqual(a.token,b.token);
 await assert.rejects(changeOwnerCredential(s.store,rotate,now+2));
 assert.equal((await s.fetch(req('/v1/owner/overview',a.token,{after:null}))).status,401);
 const disable=parseOwnerProvision(['config','disable',id,String(now+1),'--confirm-stage',stage]);
 assert.equal((await changeOwnerCredential(s.store,disable,now+2)).state,'owner_admin_disabled');
 assert.equal((await changeOwnerCredential(s.store,status,now+2)).account.active,0);
 assert.equal((await s.fetch(req('/v1/owner/overview',b.token,{after:null}))).status,401);
});

test('owner search spans pages, retains beta-only scope and exact literal identifiers',async()=>{
 const s=await setup(),get=body=>s.fetch(req('/v1/owner/overview',own,body));
 for(let i=0;i<55;i++)await s.store.run('INSERT INTO customers VALUES(?,?,?)','stg-customer-bulk-'+String(i).padStart(3,'0'),1,'beta');
 for(const id of ['stg-customer-z_last','stg-customer-zxlast'])await s.store.run('INSERT INTO customers VALUES(?,?,?)',id,1,'beta');
 for(const [id,channel] of [['stg-customer-z-stable','stable'],['real-customer-z','beta']])await assert.rejects(s.store.run('INSERT INTO customers VALUES(?,?,?)',id,1,channel));
 const a=await (await get({after:null,search:'stg-customer-bulk-'})).json();assert.equal(a.customers.items.length,50);
 const b=await (await get({after:a.customers.next,search:'stg-customer-bulk-'})).json();assert.equal(b.customers.items.length,5);assert.equal(b.customers.next,null);
 const c=await (await get({after:null,search:'stg-customer-z_'})).json();assert.deepEqual(c.customers.items.map(x=>x.id),['stg-customer-z_last']);
 const d=await (await get({after:null,search:'stg-customer-z'})).json();assert.deepEqual(d.customers.items.map(x=>x.id),['stg-customer-z_last','stg-customer-zxlast']);
 assert.deepEqual((await (await get({after:null,search:'real-customer'})).json()).customers.items,[]);
 for(const bad of [42,'%','A','a b','a'.repeat(78),''])assert.equal((await get({after:null,search:bad})).status,400);
 assert.equal((await get({after:null,search:'stg-customer-',channel:'stable'})).status,400);
});

test('D1 REST total_changes includes owner credential history triggers; precise readback is mandatory',async()=>{
 const {changeOwnerCredential}=await import('../owner-admin-provision.mjs');
 const s=await setup(),id='stg-owner-real-d1',counts=[];
 const total=()=>s.db.db.prepare('SELECT total_changes() AS n').get().n;
 const d1={one:(...args)=>s.store.one(...args),run:async(...args)=>{
  const before=total();await s.store.run(...args);
  const delta=total()-before;counts.push(delta);return {meta:{changes:delta,served_by_primary:true}};
 }};
 const a=await changeOwnerCredential(d1,{action:'create',id,expected:null},now);
 const b=await changeOwnerCredential(d1,{action:'rotate',id,expected:now},now+1);
 assert.notEqual(a.token,b.token);
 assert.equal((await changeOwnerCredential(d1,{action:'status',id},now+1)).account.credential_hash,undefined);
 assert.equal((await s.store.one('SELECT count(*) AS n FROM owner_admin_credential_history WHERE owner_id=?',id)).n,2);
 assert.equal((await s.fetch(req('/v1/owner/overview',a.token,{after:null}))).status,401);
 // A freshly rotated credential must not authenticate before its issued_at.
 assert.equal((await s.fetch(req('/v1/owner/overview',b.token,{after:null}))).status,401);
 const rotatedFetch=createGateway({store:s.store,objects:new LocalR2(),origin,now:()=>now+1,remoteIdentity:()=> 'fixture-network',adminUI:true,ownerUI:true});
 assert.equal((await rotatedFetch(req('/v1/owner/overview',a.token,{after:null}))).status,401);
 assert.equal((await rotatedFetch(req('/v1/owner/overview',b.token,{after:null}))).status,200);
 await changeOwnerCredential(d1,{action:'disable',id,expected:now+1},now+2);
 assert.deepEqual(counts,[2,2,1]);
 const falseAck={one:(...args)=>s.store.one(...args),run:async()=>({meta:{changes:2,served_by_primary:true}})};
 await assert.rejects(changeOwnerCredential(falseAck,{action:'create',id:'stg-owner-not-written',expected:null},now));
 const missingHistory={one:(sql,...args)=>sql.includes('owner_admin_credential_history')?Promise.resolve(null):s.store.one(sql,...args),run:(...args)=>d1.run(...args)};
 await assert.rejects(changeOwnerCredential(missingHistory,{action:'create',id:'stg-owner-proof-missing',expected:null},now));
});
