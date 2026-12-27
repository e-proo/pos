import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {createGateway,SqlStore,sha256} from '../core.mjs';
import {LocalD1,LocalR2} from './local-adapter.mjs';
const origin='https://pos-staging.example.test';
const now=1800000000,owner='a'.repeat(64),scopedA='b'.repeat(64),scopedB='c'.repeat(64),revoked='d'.repeat(64),device='e'.repeat(64),publisher='f'.repeat(64);
const request=(path,token=null,body=null,headers={},method=body===null?'GET':'POST')=>new Request(origin+path,{method,headers:{...(token?{Authorization:'Bearer '+token}:{}),...(body===null?{}:{'Content-Type':'application/json'}),...headers},...(body===null?{}:{body:JSON.stringify(body)})});
const data=(customer=null,customer_after=null,device_after=null)=>({customer,customer_after,device_after});
async function setup(adminUI=true){
 const db=new LocalD1(),store=new SqlStore(db),run=(s,...a)=>store.run(s,...a);
 for(const id of ['c-a','c-b','c-stable'])await run('INSERT INTO customers VALUES(?,?,?)',id,1,id==='c-stable'?'stable':'beta');
 for(const [id,c,t,active,expires] of [['owner',null,owner,1,now+3600],['a','c-a',scopedA,1,now+3600],['b','c-b',scopedB,1,now+3600],['revoked',null,revoked,0,now+3600]])await run('INSERT INTO support_accounts VALUES(?,?,?,?,?)',id,c,await sha256(t),active,expires);
 await run("INSERT INTO publisher_accounts VALUES('publisher','publisher',?,1,?)",await sha256(publisher),now+3600);
 for(const [id,c,hash,ch] of [['dev-a','c-a',await sha256(device),'beta'],['dev-b','c-b',await sha256('other-device'),'beta'],['dev-stable','c-stable',await sha256('stable-device'),'stable']])await run('INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires) VALUES(?,?,?,?,1,0,?,?)',id,c,hash,ch,now-1,now+3600);
 // Synthetic DB fixture, using real schema transitions, not publisher acceptance.
 const blob='0'.repeat(64);await run('INSERT INTO blobs VALUES(?,?)',blob,1);
 const release=async(id,version,pilot=false,published=true)=>{
  await run("INSERT INTO releases(id,channel,visibility,version,state,created_by,record_digest,catalog_sha,expires,rollout) VALUES(?,'beta','private',?,'draft','builder',?,?,?,10000)",id,version,blob,blob,now+3600);
  if(pilot){
   await run("INSERT INTO release_authority(release_id,entry_index,package_type,package_release_id,package_sequence,archive_sha,manifest_sha,envelope_sha,ci_sha,decision_sha,artifact_sha,scope) VALUES(?,0,'application',?, ?,?,?,?,?,?,?,'pilot')",id,'app-'+id,version,blob,blob,blob,blob,blob,blob);
   await run('INSERT INTO release_pilot VALUES(?,?)',id,'c-a');
   for(const name of ['catalog.json','p0.package.json','p0.manifest.json','p0.zip'])await run('INSERT INTO release_files VALUES(?,?,?)',id,name,blob);
   await run('INSERT INTO release_seals VALUES(?,?)',id,blob);
  }
  if(published){await run("UPDATE releases SET state='approved',approved_by='reviewer',approved_digest=? WHERE id=?",blob,id);await run("UPDATE releases SET state='published' WHERE id=?",id);if(version===1)await run("INSERT INTO channel_heads VALUES('beta','private',?,?)",id,version);else await run("UPDATE channel_heads SET release_id=?,version=? WHERE channel='beta' AND visibility='private'",id,version);}
 };
 await release('common-beta',1);await release('pilot-a',2,true);await release('draft-hidden',3,false,false);
 return {store,db,fetch:createGateway({store,objects:new LocalR2(),origin,now:()=>now,remoteIdentity:()=> 'test-network',adminUI})};
}
test('opt-in only, safe static resources, no credentials embedded',async()=>{
 const off=await setup(false);assert.equal((await off.fetch(request('/admin'))).status,404);assert.equal((await off.fetch(request('/v1/support/overview',owner,data()))).status,404);
 const on=await setup();const h=await on.fetch(request('/admin'));assert.equal(h.status,200);assert.equal(h.headers.get('cache-control'),'no-store');assert.match(h.headers.get('content-security-policy'),/frame-ancestors 'none'/);assert.doesNotMatch(await h.text(),/credential_hash|code_hash/);
 const j=await on.fetch(request('/admin/app.js'));const script=await j.text();new vm.Script(script);assert(!/localStorage|sessionStorage|innerHTML/.test(script));assert.equal((await on.fetch(request('/admin/style.css'))).status,200);assert.equal((await on.fetch(request('/admin',null,{}))).status,405);
});
test('global and scoped support inventory, exact safe projections, hidden drafts/pilot',async()=>{
 const s=await setup(), get=(token,v)=>s.fetch(request('/v1/support/overview',token,v));
 const a=await get(owner,data('c-a'));assert.equal(a.status,200);const v=await a.json();assert.equal(v.customers.items.length,3);assert.deepEqual(v.devices.items.map(d=>d.id),['dev-a']);assert.deepEqual(v.releases.map(r=>r.id),['pilot-a','common-beta']);assert.equal(v.releases[0].current_head,1);
 const b=await (await get(scopedB,data('c-b'))).json();assert.deepEqual(b.customers.items.map(c=>c.id),['c-b']);assert.deepEqual(b.devices.items.map(d=>d.id),['dev-b']);assert.deepEqual(b.releases.map(r=>r.id),['common-beta']);assert.equal((await get(scopedB,data('c-a'))).status,404);
 const raw=JSON.stringify(v);assert(!/credential_hash|code_hash|secret_hash|record_digest|approved_by|activation_id/.test(raw));assert(!raw.includes(owner));assert(!raw.includes(await sha256(device)));assert(!raw.includes('draft-hidden'));
 for(const t of [null,revoked,device,publisher,'1'.repeat(64)])assert.equal((await get(t,data())).status,401);
 await s.store.run("UPDATE support_accounts SET active=0 WHERE id='a'");assert.equal((await get(scopedA,data())).status,401);
});
test('activation and revoke stay scoped, explicit requests only, no publication mutation',async()=>{
 const s=await setup();
 assert.equal((await s.fetch(request('/v1/support/activation',scopedB,{customer:'c-a',replace:null}))).status,404);
 assert.equal((await s.fetch(request('/v1/support/revoke',scopedB,{device:'dev-a'}))).status,404);
 const a=await s.fetch(request('/v1/support/activation',scopedA,{customer:'c-a',replace:null},{Origin:origin}));assert.equal(a.status,201);const activation=await a.json();assert.match(activation.code,/^[a-f0-9]{64}$/);
 const inv=await (await s.fetch(request('/v1/support/overview',scopedA,data('c-a')))).text();assert(!inv.includes(activation.code));assert(!inv.includes(await sha256(activation.code)));
 const cross=await s.fetch(request('/v1/support/revoke',scopedA,{device:'dev-a'},{Origin:'https://other.example.test'}));assert.equal(cross.status,403);
 assert.equal((await s.fetch(request('/v1/support/revoke',scopedA,{device:'dev-a'},{Origin:origin}))).status,200);assert.equal((await s.store.one("SELECT active FROM devices WHERE id='dev-a'")).active,0);assert.equal((await s.store.one("SELECT active FROM devices WHERE id='dev-b'")).active,1);
 assert.equal((await s.store.one("SELECT state FROM releases WHERE id='pilot-a'")).state,'published');
});
test('bounded pagination and invalid request denial',async()=>{
 const s=await setup();for(let i=0;i<55;i++)await s.store.run('INSERT INTO customers VALUES(?,?,?)','test-'+String(i).padStart(3,'0'),1,'beta');
 const first=await (await s.fetch(request('/v1/support/overview',owner,data()))).json();assert.equal(first.customers.items.length,50);assert(first.customers.next);
 const second=await (await s.fetch(request('/v1/support/overview',owner,data(null,first.customers.next)))).json();assert.equal(second.customers.items.length,8);assert.equal(second.customers.next,null);assert(!first.customers.items.some(x=>second.customers.items.some(y=>x.id===y.id)));
 for(const b of [{customer:'c-a'},data("x' OR 1=1"),data(null,null,'dev-a'),{...data(),role:'owner'}])assert.equal((await s.fetch(request('/v1/support/overview',owner,b))).status,400);
 assert.equal((await s.fetch(request('/v1/support/overview?token=secret',owner,data()))).status,404);
});

test('prefix search reaches later pages without extending support scope or interpreting wildcards',async()=>{
 const s=await setup(),get=(token,body)=>s.fetch(request('/v1/support/overview',token,body));
 for(let i=0;i<55;i++)await s.store.run('INSERT INTO customers VALUES(?,?,?)','bulk-'+String(i).padStart(3,'0'),1,'beta');
 for(const id of ['bulk_match-one','bulkXmatch-two','zz-last'])await s.store.run('INSERT INTO customers VALUES(?,?,?)',id,1,'beta');
 const first=await (await get(owner,data())).json();assert(!first.customers.items.some(x=>x.id==='zz-last'));
 const last=await (await get(owner,{...data(),customer_search:'zz-'})).json();assert.deepEqual(last.customers.items.map(x=>x.id),['zz-last']);
 const literal=await (await get(owner,{...data(),customer_search:'bulk_match'})).json();assert.deepEqual(literal.customers.items.map(x=>x.id),['bulk_match-one']);
 const filtered=await (await get(owner,{...data(),customer_search:'bulk-'})).json();assert.equal(filtered.customers.items.length,50);
 const next=await (await get(owner,{...data(null,filtered.customers.next),customer_search:'bulk-'})).json();assert.equal(next.customers.items.length,5);assert.equal(next.customers.next,null);
 assert.deepEqual((await (await get(scopedA,{...data(),customer_search:'zz-'})).json()).customers.items,[]);
 assert.equal((await get(scopedA,{...data('c-b'),customer_search:'c-b'})).status,404);
 for(const q of ['','%','a b',"x' OR 1=1",'a'.repeat(101),42])assert.equal((await get(owner,{...data(),customer_search:q})).status,400);
 assert.equal((await get(owner,{...data(),device_search:'dev-'})).status,400);
});

test('device prefix search is constrained to the explicitly selected customer',async()=>{
 const s=await setup(),get=(token,body)=>s.fetch(request('/v1/support/overview',token,body));
 for(let i=0;i<105;i++){const id='bulk-dev-'+String(i).padStart(3,'0');await s.store.run('INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires) VALUES(?,?,?,?,1,0,?,?)',id,'c-a',await sha256(id),'beta',now-1,now+3600);}
 const a=await (await get(scopedA,{...data('c-a'),device_search:'bulk-dev-104'})).json();assert.deepEqual(a.devices.items.map(d=>d.id),['bulk-dev-104']);
 const filtered=await (await get(owner,{...data('c-a'),device_search:'bulk-dev-'})).json();assert.equal(filtered.devices.items.length,100);
 const next=await (await get(owner,{...data('c-a',null,filtered.devices.next),device_search:'bulk-dev-'})).json();assert.equal(next.devices.items.length,5);assert.equal(next.devices.next,null);
 const b=await (await get(scopedB,{...data('c-b'),device_search:'bulk-dev-'})).json();assert.deepEqual(b.devices.items,[]);
 assert.equal((await get(scopedB,{...data('c-a'),device_search:'bulk-dev-104'})).status,404);
 assert.equal((await get(owner,{...data('c-a'),device_search:'%'})).status,400);
});

test('admin mutations share an accessible first-party confirmation dialog; no browser prompts',async()=>{
 const s=await setup(),html=await (await s.fetch(request('/admin'))).text(),js=await (await s.fetch(request('/admin/app.js'))).text(),css=await (await s.fetch(request('/admin/style.css'))).text();
 assert.match(html,/<dialog id="actionDialog"[^>]+aria-labelledby="actionTitle"[^>]+aria-describedby="actionDescription"/);
 assert.match(html,/id="actionExpected"[^>]+readonly/);
 assert.match(html,/id="actionConfirm"[^>]+disabled/);
 assert.match(js,/actionEntry\.value===pendingAction\.expected/);
 assert.match(js,/navigator\.clipboard\.writeText\(current\.expected\)/);
 assert.match(js,/current\.session===token&&current\.role===role/);
 assert.match(js,/expected:'REVOKE '\+d\.id/);
 assert.doesNotMatch(js,/\b(?:prompt|confirm)\s*\(/);
 assert.match(css,/\.action-dialog::backdrop/);assert.match(css,/max-height:calc\(100dvh - 24px\)/);
});
