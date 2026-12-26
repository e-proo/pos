import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp,rm,readdir,readFile} from 'node:fs/promises';
import {join} from 'node:path';
import {tmpdir} from 'node:os';
import {runProviderSession,validateResource} from './provider-staging-session.mjs';
const stageId='5'.repeat(64),bucketName='pos-staging-'+stageId.slice(0,16),origin='https://'+bucketName+'.fixture-customer.workers.dev';
const resource={accountId:'1'.repeat(32),databaseId:'00000000-0000-4000-8000-000000000001',databaseName:bucketName,bucketName,stageId,workersDevAccount:'fixture-customer'};
const roles={builder:'a'.repeat(64),approver:'b'.repeat(64),publisher:'c'.repeat(64),support:'d'.repeat(64)};
const env={POS_STAGING_D1_TOKEN:'e'.repeat(40),POS_STAGING_R2_ACCESS_KEY:'f'.repeat(32),POS_STAGING_R2_SECRET_KEY:'g'.repeat(64)};
const ident={sha256:'7'.repeat(64),bytes:24600},release='8'.repeat(64),digest='9'.repeat(64),t=1000,expires=t+1800,betaRootPin='6'.repeat(64);
async function fixture(options={}){
 const parent=await mkdtemp(join(tmpdir(),'pos-session-unit-')),out=join(parent,'out'),log=[],events=[];
 let state='not_found';
 const args={resource,workdir:out,schemaDir:parent,env,confirm:'--confirm-isolated-synthetic-session',emit:e=>events.push(e),waitForDeployment:async()=>{log.push('wait');return !options.cancel;}};
 const deps={
  now:()=>t,
  prepare:async()=>{log.push('prepare');return {state:'synthetic_provider_staging_kit'};},
  verifyKit:async()=>ident,
  initialize:async(r,k,s,e,f,{consume})=>{assert.equal(r.stageId,stageId);assert.equal(e.POS_STAGING_D1_TOKEN,env.POS_STAGING_D1_TOKEN);log.push('bootstrap');
   await consume({report:{state:'initialized_verified',commercial:false,stageId,expires,ddlStatements:70,roles:4},worker:{name:bucketName,workers_dev:true,preview_urls:false},config:{origin,betaRootPin},roleTokens:roles});},
  action:async(args,roleEnv)=>{
   const [, , action,...params]=args;log.push(action+(action==='status'?':'+params[1]:''));
   assert.equal(roleEnv.POS_STAGING_BUILDER_TOKEN,roles.builder);
   assert.equal(roleEnv.POS_STAGING_APPROVER_TOKEN,roles.approver);
   assert.equal(roleEnv.POS_STAGING_PUBLISHER_TOKEN,roles.publisher);
   if(action==='preflight')return {state:'staging_resource_identity_confirmed',commercial:false};
   if(action==='draft'){state='draft';return {state:'drafted',release,digest,commercial:false};}
   if(action==='status')return {state,digest:options.badDigest&&state==='draft'?'5'.repeat(64):digest,current_head:state==='published',commercial:false,release,expired:false};
   if(action==='approve'){assert.equal(state,'draft');assert.deepEqual(params,[release,digest,'--confirm-staging']);state='approved';return {state,release,commercial:false};}
   if(action==='publish'){assert.equal(state,'approved');state='published';return {state:'published_staging_only',release,commercial:false};}
   if(action==='withdraw'){assert.equal(state,'published');state='withdrawn';return {state,release,commercial:false};}
   throw Error('unexpected action');
  },
  smoke:async({config,customer,release:r,name,expectedSha,expectedBytes,supportToken,preflight,confirm})=>{
   log.push('smoke');assert.deepEqual([config.origin,customer,r,name,expectedSha,expectedBytes,supportToken,confirm],[origin,'stg-customer-test-1',release,'p0.zip',ident.sha256,ident.bytes,roles.support,true]);
   assert.equal((await preflight()).state,'staging_resource_identity_confirmed');
   if(options.smokeFailure)throw Error('simulated network error');
   return {commercial:false,range_resume_verified:true,device_revoked:true,revoked_grant_denied:true,archive_sha256:ident.sha256,archive_bytes:ident.bytes};
  }
 };
 return {args,deps,parent,out,log,events};
}
const clean=f=>rm(f.parent,{recursive:true,force:true});
test('exact dedicated scope; no secrets in events or public config; verified roles, smoke and withdrawal in order',async()=>{
 const f=await fixture();try{
  const r=await runProviderSession(f.args,f.deps);
  assert.equal(r.state,'synthetic_provider_session_pass');assert.equal(r.release_withdrawn,true);
  assert.deepEqual(f.log,['prepare','bootstrap','wait','preflight','draft','status:approver','approve','status:publisher','publish','status:publisher','smoke','preflight','status:publisher','withdraw','status:publisher']);
  const saved=await Promise.all((await readdir(f.out)).map(x=>readFile(join(f.out,x),'utf8')));
  for(const secret of [...Object.values(env),...Object.values(roles)])assert(![...saved,JSON.stringify(f.events)].some(x=>x.includes(secret)));
 }finally{await clean(f);}
});
test('no publication without confirmed Worker; no reusing initialized directory',async()=>{
 const f=await fixture({cancel:true});try{
  await assert.rejects(runProviderSession(f.args,f.deps),/await_worker/);
  assert.deepEqual(f.log,['prepare','bootstrap','wait']);
  await assert.rejects(runProviderSession(f.args,f.deps));assert.equal(f.log.length,3);
 }finally{await clean(f);}
});
test('wrong review digest stops before approval or publication',async()=>{
 const f=await fixture({badDigest:true});try{
  await assert.rejects(runProviderSession(f.args,f.deps),/approve/);
  assert(!f.log.includes('approve')&&!f.log.includes('publish'));
 }finally{await clean(f);}
});
test('network smoke failure withdraws only verified exact synthetic release and never claims success',async()=>{
 const f=await fixture({smokeFailure:true});try{
  await assert.rejects(runProviderSession(f.args,f.deps),/withdraw/);
  assert(f.log.includes('withdraw'));assert.equal(f.events.length,1);
 }finally{await clean(f);}
});
test('wrong resource or missing confirmation prevents any work',async()=>{
 const f=await fixture();try{
  assert.throws(()=>validateResource({...resource,bucketName:'other'}));
  await assert.rejects(runProviderSession({...f.args,confirm:'no'},f.deps));
  assert.equal(f.log.length,0);
 }finally{await clean(f);}
});
