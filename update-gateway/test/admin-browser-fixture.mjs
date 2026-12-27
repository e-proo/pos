import {createServer} from 'node:https';import {readFileSync} from 'node:fs';import {createGateway,SqlStore,sha256} from '../core.mjs';import {LocalD1,LocalR2} from './local-adapter.mjs';
const port=19489,origin='https://127.0.0.1:'+port,db=new LocalD1(),store=new SqlStore(db),now=Math.floor(Date.now()/1000),secret='a'.repeat(64);
for(const [id,ch,active] of [['STORE-001','beta',1],['STORE-002','stable',1],['STORE-003','beta',0]])await store.run('INSERT INTO customers VALUES(?,?,?)',id,active,ch);
await store.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','fixture-owner',null,await sha256(secret),1,now+3600);
for(const [id,c,ch,active] of [['a'.repeat(64),'STORE-001','beta',1],['b'.repeat(64),'STORE-001','beta',0],['c'.repeat(64),'STORE-002','stable',1]])await store.run('INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires) VALUES(?,?,?,?,?,0,?,?)',id,c,await sha256('fixture-'+id),ch,active,now-600,now+86400*30);
if(process.env.POS_ADMIN_SEARCH_FIXTURE==='1'){
 for(let i=0;i<55;i++)await store.run('INSERT INTO customers VALUES(?,?,?)','bulk-'+String(i).padStart(3,'0'),1,'beta');
 await store.run('INSERT INTO customers VALUES(?,?,?)','zz-last',1,'beta');
 for(let i=0;i<105;i++){const id='zz-device-'+String(i).padStart(3,'0');await store.run('INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires) VALUES(?,?,?,?,1,0,?,?)',id,'zz-last',await sha256('fixture-'+id),'beta',now-600,now+86400*30);}
}
const h='0'.repeat(64);await store.run('INSERT INTO blobs VALUES(?,?)',h,1);
for(const [id,channel,visibility,version] of [['beta-5','beta','private',5],['stable-2','stable','private',2]]){await store.run("INSERT INTO releases(id,channel,visibility,version,state,created_by,record_digest,catalog_sha,expires,rollout) VALUES(?,?,?,?,'draft','builder',?,?,?,10000)",id,channel,visibility,version,h,h,now+86400);await store.run("UPDATE releases SET state='approved',approved_by='reviewer',approved_digest=? WHERE id=?",h,id);await store.run("UPDATE releases SET state='published' WHERE id=?",id);await store.run("INSERT INTO channel_heads VALUES(?,?,?,?)",channel,visibility,id,version);}
const handle=createGateway({store,objects:new LocalR2(),origin,now:()=>now,remoteIdentity:()=> 'local-browser-test',adminUI:true});
const server=createServer({key:readFileSync((process.env.POS_ADMIN_CERT_DIR||'/tmp/pos-admin-preview')+'/key.pem'),cert:readFileSync((process.env.POS_ADMIN_CERT_DIR||'/tmp/pos-admin-preview')+'/cert.pem')},async(req,res)=>{try{let data=[];for await(const c of req)data.push(c);const r=await handle(new Request(origin+req.url,{method:req.method,headers:req.headers,...(data.length?{body:Buffer.concat(data)}:{})}));res.writeHead(r.status,Object.fromEntries(r.headers));res.end(Buffer.from(await r.arrayBuffer()));}catch{res.writeHead(500);res.end('fixture unavailable');}});
server.listen(port,'127.0.0.1',()=>console.log('FIXTURE READY '+origin));
