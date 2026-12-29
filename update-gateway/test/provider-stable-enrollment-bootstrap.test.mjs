import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {createHash} from 'node:crypto';
import {bootstrapStableEnrollment,enrollmentDDL} from '../provider-stable-enrollment-bootstrap.mjs';
const pilotId='a'.repeat(64),name='pos-stable-enroll-'+pilotId.slice(0,16);
const config={format:1,pilotId,stableRootPin:'b'.repeat(64),deliveryPin:'c'.repeat(64),customerRef:'fixture-cashier-01',account:'isolated-lab',origin:'https://'+name+'.isolated-lab.workers.dev',accountId:'1'.repeat(32),databaseId:'01234567-0123-0123-0123-0123456789ab',bucketName:name};
const env={POS_STABLE_D1_TOKEN:'synthetic-local-d1-token',POS_STABLE_R2_ACCESS_KEY:'synthetic-local-access-key',POS_STABLE_R2_SECRET_KEY:'synthetic-local-secret-key',POS_STABLE_SUPPORT_TOKEN:'d'.repeat(64)};
const now=()=>100000,verify=async()=>({record_sha256:config.deliveryPin,customer_device_ref:config.customerRef,approved_for_one_supervised_install:true,publication_authorized:false,expires_at:now()+86400});
const sha=b=>createHash('sha256').update(b).digest('hex');
const response=result=>new Response(JSON.stringify({success:true,errors:[],result}),{headers:{'content-type':'application/json'}});
const dir=new URL('../',import.meta.url).pathname;
function fixture({empty=true,wrong=false,lost=false}={}){
 const db=new DatabaseSync(':memory:');db.exec('PRAGMA foreign_keys=ON');if(!empty)db.exec('CREATE TABLE previous_customer(id TEXT)');
 let object=null,calls=0,puts=0,closed=false;
 const fetchImpl=async(url,opts)=>{
  calls++;assert.equal(opts.redirect,'error');assert.equal(opts.headers.Authorization,'Bearer '+env.POS_STABLE_D1_TOKEN);
  const base='https://api.cloudflare.com/client/v4/accounts/'+config.accountId+'/d1/database/'+config.databaseId;
  if(opts.method==='GET'){assert.equal(url,base);return response({uuid:config.databaseId,name:wrong?'existing':name});}
  assert.equal(url,base+'/query');const {batch}=JSON.parse(opts.body);
  db.exec('BEGIN');try{
    const rows=batch.map(({sql,params})=>{
      const q=db.prepare(sql);
      if(/^\s*SELECT/i.test(sql))return {success:true,results:q.all(...params),meta:{changes:0,served_by_primary:true}};
      const r=q.run(...params);return {success:true,results:[],meta:{changes:Number(r.changes),served_by_primary:true}};
    });db.exec('COMMIT');
    if(lost&&batch.length>10)throw Error('lost '+env.POS_STABLE_D1_TOKEN);
    return response(rows);
  }catch(e){if(db.isTransaction)db.exec('ROLLBACK');throw e;}
 };
 const clientFactory=cfg=>{
  assert.equal(cfg.maxAttempts,1);assert.equal(cfg.endpoint,'https://'+config.accountId+'.r2.cloudflarestorage.com');
  return {destroy(){closed=true;},async send(command){const k=command.constructor.name,v=command.input;assert.equal(v.Bucket,name);
   if(k==='ListObjectsV2Command')return {IsTruncated:false,Contents:object?[{Key:object.key}]:[]};
   if(k==='PutObjectCommand'){assert.equal(v.IfNoneMatch,'*');assert.equal(v.ChecksumSHA256,Buffer.from(sha(v.Body),'hex').toString('base64'));assert.equal(object,null);puts++;object={key:v.Key,bytes:Buffer.from(v.Body),digest:v.ChecksumSHA256};return {$metadata:{httpStatusCode:200}};}
   assert.equal(v.Key,object.key);assert.equal(v.ChecksumMode,'ENABLED');return {ContentLength:object.bytes.length,ChecksumSHA256:object.digest,...(k==='GetObjectCommand'?{Body:(async function*(){yield object.bytes;})()}: {})};
  }};
 };
 return {db,options:{fetchImpl,clientFactory,now,verify},stats:()=>({calls,puts,closed})};
}
test('pinned DDL, verified approval, real SQLite atomic initialization and R2 create-only marker; no secret in receipt',async()=>{
 assert.equal((await enrollmentDDL(dir)).length,72);
 const f=fixture();try{
  await assert.rejects(bootstrapStableEnrollment(config,{},dir,env,'wrong',f.options));assert.equal(f.stats().calls,0);
  const result=await bootstrapStableEnrollment(config,{},dir,env,'--confirm-initialize-empty-stable-enrollment',f.options);
  assert.equal(result.worker_deployed,false);assert.equal(result.publication_authorized,false);assert.equal(result.customer_ref,config.customerRef);
  assert.equal(f.stats().puts,1);assert.equal(f.stats().closed,true);
  assert.equal(f.db.prepare('SELECT credential_hash FROM support_accounts').get().credential_hash,sha(env.POS_STABLE_SUPPORT_TOKEN));
  assert.equal(f.db.prepare('SELECT channel FROM customers').get().channel,'stable');
  for(const value of Object.values(env))assert.ok(!JSON.stringify(result).includes(value));
  await assert.rejects(bootstrapStableEnrollment(config,{},dir,env,'--confirm-initialize-empty-stable-enrollment',f.options),/preflight/);
  assert.equal(f.stats().puts,1);
 }finally{f.db.close();}
});
test('wrong account, nonempty D1, invalid proof, and lost committed response fail closed without retry or token output',async()=>{
 for(const params of [{wrong:true},{empty:false},{lost:true},{}]){
  const f=fixture(params);try{
   const opts=Object.keys(params).length?f.options:{...f.options,verify:async()=>({...await verify(),publication_authorized:true})};
   await assert.rejects(bootstrapStableEnrollment(config,{},dir,env,'--confirm-initialize-empty-stable-enrollment',opts),e=>!Object.values(env).some(v=>e.message.includes(v)));
   assert.equal(f.stats().puts,0);
   if(params.lost)assert.equal(f.db.prepare('SELECT count(*) AS n FROM customers').get().n,1);
   if(!Object.keys(params).length)assert.equal(f.stats().calls,0);
  }finally{f.db.close();}
 }
});
