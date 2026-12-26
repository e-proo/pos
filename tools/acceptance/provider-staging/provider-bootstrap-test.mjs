import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {createHash} from 'node:crypto';
import {readFile,mkdtemp,cp,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {bootstrap,preparePlan} from './provider-bootstrap.mjs';
const kit=process.env.POS_BOOTSTRAP_TEST_KIT, schema=fileURLToPath(new URL('../../../update-gateway/',import.meta.url));
assert(kit,'fresh local synthetic fixture required');
const id='a'.repeat(64),name='pos-staging-'+id.slice(0,16);
const resource={stageId:id,accountId:'1'.repeat(32),databaseId:'00000000-0000-4000-8000-000000000001',databaseName:name,bucketName:name,workersDevAccount:'fixture'};
const env={POS_STAGING_D1_TOKEN:'t'.repeat(32),POS_STAGING_R2_ACCESS_KEY:'a'.repeat(32),POS_STAGING_R2_SECRET_KEY:'b'.repeat(64)};
const confirm='--confirm-initialize-empty-synthetic-stage';
const hash=b=>createHash('sha256').update(b).digest('hex');
function fixture(mode='ok'){
 const db=new DatabaseSync(':memory:');db.exec('PRAGMA foreign_keys=ON');
 let calls=[],object=null;let mutate=0,consume=0;const results=r=>new Response(JSON.stringify({success:true,errors:[],result:r}),{headers:{'Content-Type':'application/json'}});
 if(mode==='nonempty-db')db.exec('CREATE TABLE preexisting(x)');
 if(mode==='nonempty-bucket')object=Buffer.from('unrelated');
 const options={
  fetchImpl:async(url,req)=>{
   calls.push(req.method+' D1');assert(url.startsWith('https://api.cloudflare.com/client/v4/accounts/'+resource.accountId+'/d1/database/'+resource.databaseId));
   if(req.method==='GET')return results({uuid:mode==='wrong-db'?'other':resource.databaseId,name:resource.databaseName});
   let batch=JSON.parse(req.body).batch;const isDDL=batch.some(x=>x.sql.startsWith('CREATE TABLE'));
   if(isDDL)mutate++;
   db.exec('BEGIN');try{
    let rr=batch.map(({sql,params},j)=>{
     if(isDDL&&j===50&&mode==='ddl-failure')throw Error('simulated SQL failure');
     let statement=db.prepare(sql),isRead=/^SELECT /.test(sql);
     let rows=isRead?statement.all(...params):[];
     if(!isRead)statement.run(...params);
     return {success:true,meta:{served_by_primary:mode!=='unconfirmed-primary',changes:isRead?0:1},results:rows};
    });db.exec('COMMIT');
    if(isDDL&&mode==='d1-lost-response')throw Error('response lost after commit');
    return results(rr);
   }catch(e){try{db.exec('ROLLBACK');}catch{}throw e;}
  },
  clientFactory:cfg=>{assert.equal(cfg.endpoint,'https://'+resource.accountId+'.r2.cloudflarestorage.com');assert.equal(cfg.maxAttempts,1);return {send:async(command)=>{
   let name=command.constructor.name,i=command.input;calls.push(name);assert.equal(i.Bucket,resource.bucketName);
   if(name==='ListObjectsV2Command')return {IsTruncated:false,Contents:object?[{Key:'some-object'}]:[]};
   if(name==='PutObjectCommand'){assert.equal(i.IfNoneMatch,'*');assert.equal(i.Key,'pos-staging/identity.json');if(mode==='collision')throw Error('412');assert.equal(object,null);object=Buffer.from(i.Body);assert.equal(i.ChecksumSHA256,Buffer.from(hash(object),'hex').toString('base64'));return {$metadata:{httpStatusCode:200}};}
   if(name==='HeadObjectCommand')return {ContentLength:object.length,ChecksumSHA256:mode==='bad-head'?'wrong':Buffer.from(hash(object),'hex').toString('base64')};
   if(name==='GetObjectCommand')return {ContentLength:object.length,ChecksumSHA256:Buffer.from(hash(object),'hex').toString('base64'),Body:(async function*(){yield object;})()};
   throw Error('unexpected destructive or remote command');
  }}},
  consume:async({report,roleTokens,worker})=>{
   consume++;assert.equal(report.commercial,false);assert.equal(worker.preview_urls,false);assert.equal(worker.workers_dev,true);assert.equal(worker.name,resource.bucketName);
   assert.equal(new Set(Object.values(roleTokens)).size,4);
   for(const [role,t] of Object.entries(roleTokens)){
    const table=role==='support'?'support_accounts':'publisher_accounts';assert.equal(db.prepare('SELECT credential_hash FROM '+table+' WHERE id=?').get('stg-'+role).credential_hash,hash(t));
    assert(!JSON.stringify(report).includes(t));assert(!JSON.stringify(worker).includes(t));
   }
  }
 };
 return {db,options,calls,get object(){return object;},get mutate(){return mutate;},get consume(){return consume;}};
}
const execute=(f,over={})=>bootstrap(over.resource??resource,over.kit??kit,over.schema??schema,env,over.confirm??confirm,{...f.options,...over.options});
test('fresh fixture and exact pinned schema; one atomic D1 batch and one conditional marker, in-memory distinct roles',async()=>{
 const f=fixture();const r=await execute(f);
 assert.equal(r.state,'initialized_verified');assert.equal(r.ddlStatements,70);assert.equal(f.mutate,1);assert.equal(f.consume,1);assert.equal(f.calls.filter(x=>x==='PutObjectCommand').length,1);
 assert.throws(()=>f.db.exec("INSERT INTO customers VALUES('real-client',1,'beta')"));assert.throws(()=>f.db.exec("INSERT INTO customers VALUES('stg-stable',1,'stable')"));assert.throws(()=>f.db.exec('DELETE FROM provider_staging_identity'));
 assert.equal(hash(f.object),f.db.prepare('SELECT marker_sha FROM provider_staging_identity').get().marker_sha);
 assert(!JSON.stringify(r).includes(env.POS_STAGING_R2_SECRET_KEY));
});
test('wrong resource/confirmation and stale kit rejected before provider calls',async()=>{
 for(const over of [{resource:{...resource,bucketName:'other'}},{confirm:'wrong'},{options:{now:()=>Math.floor(Date.now()/1000)+3600}}]){
  const f=fixture();await assert.rejects(execute(f,over));assert.equal(f.calls.length,0);
 }
});
test('tampered source and pin rejected before calls',async()=>{
 const dir=await mkdtemp(join(tmpdir(),'bootstrap-tamper-'));await cp(schema+'schema.sql',join(dir,'schema.sql'));await cp(schema+'provider-staging-schema.sql',join(dir,'provider-staging-schema.sql'));await writeFile(join(dir,'schema.sql'),'CREATE TABLE tampered(x);');
 const f=fixture();await assert.rejects(execute(f,{schema:dir}));assert.equal(f.calls.length,0);
 const copy=await mkdtemp(join(tmpdir(),'bootstrap-kit-tamper-'));await cp(kit,copy,{recursive:true});const pins=JSON.parse(await readFile(join(copy,'pins.json')));pins.review_pin='f'.repeat(64);await writeFile(join(copy,'pins.json'),JSON.stringify(pins));
 await assert.rejects(execute(f,{kit:copy}));assert.equal(f.calls.length,0);
});
test('existing resources, wrong DB identity and unconfirmed primary rejected before any writes',async()=>{
 for(const mode of ['nonempty-db','nonempty-bucket','wrong-db','unconfirmed-primary']){
  const f=fixture(mode);await assert.rejects(execute(f),/preflight/);
  assert.equal(f.mutate,0);assert(!f.calls.includes('PutObjectCommand'));assert.equal(f.consume,0);
 }
});
test('D1 atomic error and lost response stop; no R2 marker or retry',async()=>{
 for(const mode of ['ddl-failure','d1-lost-response']){
  const f=fixture(mode);await assert.rejects(execute(f),/d1_commit_uncertain/);assert.equal(f.mutate,1);assert.equal(f.object,null);assert.equal(f.consume,0);
  const n=f.db.prepare("SELECT count(*) n FROM sqlite_master WHERE name='provider_staging_identity'").get().n;assert.equal(n,mode==='ddl-failure'?0:1);
 }
});
test('R2 marker collision or invalid checksum stop without destructive cleanup, no role consumption',async()=>{
 for(const mode of ['collision','bad-head']){
  const f=fixture(mode);await assert.rejects(execute(f),/r2_marker_uncertain/);assert.equal(f.mutate,1);assert.equal(f.consume,0);assert.equal(f.calls.filter(x=>x==='PutObjectCommand').length,1);assert(!f.calls.some(x=>/Delete/.test(x)));
  assert.equal(f.db.prepare('SELECT count(*) n FROM provider_staging_identity').get().n,1);
 }
});
