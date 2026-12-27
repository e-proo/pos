import {createServer} from 'node:https';import {readFileSync} from 'node:fs';import {createGateway,SqlStore,sha256} from '../core.mjs';import {LocalD1,LocalR2} from './local-adapter.mjs';
const port=19490,origin='https://127.0.0.1:'+port,db=new LocalD1();db.db.exec(readFileSync(new URL('../provider-staging-schema.sql',import.meta.url),'utf8'));db.db.exec(readFileSync(new URL('../owner-admin-schema.sql',import.meta.url),'utf8'));const store=new SqlStore(db),now=Math.floor(Date.now()/1000),secret='f'.repeat(64);
await store.run('INSERT INTO publisher_policy VALUES(1,?,?,?,?)','1'.repeat(64),'2'.repeat(64),'3'.repeat(64),'4'.repeat(64));await store.run('INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)','5'.repeat(64),'https://pos-staging.example.test','6'.repeat(64),'3'.repeat(64));
await store.run('INSERT INTO customers VALUES(?,?,?)','stg-customer-market',1,'beta');await store.run('INSERT INTO owner_admin_accounts VALUES(?,?,?,?,?)','stg-owner-fixture',await sha256(secret),1,now-1,now+3600);
if(process.env.POS_ADMIN_SEARCH_FIXTURE==='1'){
 for(let i=0;i<55;i++)await store.run('INSERT INTO customers VALUES(?,?,?)','stg-customer-bulk-'+String(i).padStart(3,'0'),1,'beta');
 await store.run('INSERT INTO customers VALUES(?,?,?)','stg-customer-zz-last',1,'beta');
}
const handle=createGateway({store,objects:new LocalR2(),origin,now:()=>now,remoteIdentity:()=> 'local-browser-owner-test',adminUI:true,ownerUI:true});
const server=createServer({key:readFileSync((process.env.POS_ADMIN_CERT_DIR||'/tmp/pos-admin-preview')+'/key.pem'),cert:readFileSync((process.env.POS_ADMIN_CERT_DIR||'/tmp/pos-admin-preview')+'/cert.pem')},async(req,res)=>{try{let data=[];for await(const c of req)data.push(c);const r=await handle(new Request(origin+req.url,{method:req.method,headers:req.headers,...(data.length?{body:Buffer.concat(data)}:{})}));res.writeHead(r.status,Object.fromEntries(r.headers));res.end(Buffer.from(await r.arrayBuffer()));}catch{res.writeHead(500);res.end('fixture unavailable');}});
server.listen(port,'127.0.0.1',()=>console.log('FIXTURE READY '+origin));
