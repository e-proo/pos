import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile,writeFile,mkdtemp,rm} from 'node:fs/promises';
import {join} from 'node:path';
import {tmpdir} from 'node:os';
import {createHash} from 'node:crypto';
import {validatePlan} from './ReleasePlan.mjs';
import {latestRequired,prepare,fetchArchive,verifyReadToken} from './Prepare-Candidate.mjs';
import {contractDifferences} from './Verify-FastContract.mjs';
import {REQUIRED} from './publisher-ci.mjs';
const example={format:1,source:'a'.repeat(40),version:'9.1.3',sequence:9,catalog:10,schema_from_min:20261231020000,schema_from_max:20261231020000,schema_to:20261231020000,migration:'none',from_sequence_min:8,from_sequence_max:8,beta_prior:{release:'1'.repeat(64),catalog:'2'.repeat(64),application:'9.1.2-'+'b'.repeat(40),sequence:8,schema:20261231020000,manifest:'3'.repeat(64),envelope:'4'.repeat(64)},stable_prior:{release:'5'.repeat(64),catalog:'6'.repeat(64),application:'9.1.2-'+'b'.repeat(40),sequence:8},catalog_prior:9};
test('private fast plan accepts only bounded exact sequence/schema',()=>{
 assert.equal(validatePlan(example).sequence,9);
 for(const x of [{...example,source:'HEAD'},{...example,catalog:11},{...example,from_sequence_min:6},{...example,schema_to:20271231020000},{...example,beta_prior:{...example.beta_prior,sequence:6}}])assert.throws(()=>validatePlan(x));
});
test('fast contract permits view changes but denies config/migration/dependency changes',()=>{
 const fixed=['.env.example','composer.lock','spark','public/.htaccess','app/Config/App.php','app/Database/Migrations/1.php','app/Views/sales/register.php'];
 const a={files:Object.fromEntries(fixed.map(k=>[k,{bytes:1,sha256:'a'}]))};
 const b=structuredClone(a);b.files['app/Views/sales/register.php'].sha256='b';assert.deepEqual(contractDifferences(a,b),[]);
 b.files['app/Config/App.php'].sha256='c';b.files['composer.lock'].sha256='c';delete b.files['app/Database/Migrations/1.php'];
 assert.deepEqual(contractDifferences(a,b),['app/Config/App.php','app/Database/Migrations/1.php','composer.lock']);
});
const now=Math.floor(Date.now()/1000);
const content=Buffer.from('synthetic candidate bytes');
const digest=createHash('sha256').update(content).digest('hex');
const runs=Object.keys(REQUIRED).map((path,i)=>({id:i+1,path,head_sha:example.source,head_branch:'pos/development',head_repository:{full_name:'e-proo/pos'},event:'push',run_attempt:1,status:'completed',conclusion:'success'}));
const build=runs.find(x=>x.path==='.github/workflows/build-release.yml');
const artifact={id:932,workflow_run:{id:build.id,head_sha:example.source},name:'pos-unsigned-candidate-'+example.source,size_in_bytes:content.length,digest:'sha256:'+digest,expired:false,expires_at:new Date((now+3600)*1000).toISOString()};
const provider={runs:async()=>runs,jobs:async id=>REQUIRED[runs.find(x=>x.id===id).path].map((name,i)=>({name,id:id*100+i+1,run_id:id,status:'completed',conclusion:'success'})),artifacts:async()=>[artifact]};
test('CI waits for every required workflow, rejects failed latest attempt',()=>{
 assert.equal(latestRequired(runs,example.source).ready,true);
 const p=structuredClone(runs);p[0].status='in_progress';p[0].conclusion=null;assert.equal(latestRequired(p,example.source).ready,false);
 p[0].status='completed';p[0].conclusion='failure';assert.throws(()=>latestRequired(p,example.source),/failed/);
 assert.equal(latestRequired(runs.slice(1),example.source).ready,false);
});
test('identical artifact verified; wrong digest and incomplete CI denied before signing',async()=>{
 const d=await mkdtemp(join(tmpdir(),'pos-pub-fixture-'));
 try{
  const plan=join(d,'PLAN.json'),file=join(d,'input.zip');await writeFile(plan,JSON.stringify(example));await writeFile(file,content);
  const ev=await prepare({planPath:plan,work:d,localArtifact:file,provider,maxWaitMinutes:0});
  assert.equal(ev.artifact.sha256,digest);assert.equal(ev.checks.length,7);
  await rm(join(d,'candidate.zip'));await rm(join(d,'CI-EVIDENCE.json'));await writeFile(file,'altered');
  await assert.rejects(prepare({planPath:plan,work:d,localArtifact:file,provider,maxWaitMinutes:0}),/hash differs/);
  await assert.rejects(prepare({planPath:plan,work:d,localArtifact:file,provider:{...provider,runs:async()=>runs.slice(1)},maxWaitMinutes:0}),/pending/);
 }finally{await rm(d,{recursive:true,force:true})}
});
test('download follows verified storage redirect without forwarding GitHub credential',async()=>{
 const d=await mkdtemp(join(tmpdir(),'pos-download-fixture-'));
 try{
  const target=join(d,'candidate.zip');let n=0;
  const mocked=async(url,options)=>{if(++n===1){assert.equal(options.headers.Authorization,'Bearer fixture-read-token');return new Response(null,{status:302,headers:{Location:'https://fixture.blob.core.windows.net/asset'}})}assert.equal(options.headers,undefined);assert.equal(options.redirect,'error');return new Response(content,{status:200})};
  await fetchArchive(artifact.id,content.length,target,'fixture-read-token',{fetcher:mocked});assert.deepEqual(await readFile(target),content);
  const malicious=async()=>new Response(null,{status:302,headers:{Location:'https://untrusted.example/asset'}});
  await assert.rejects(fetchArchive(artifact.id,content.length,join(d,'b'),'fixture-read-token',{fetcher:malicious}),/Unapproved/);
  await assert.rejects(fetchArchive(artifact.id,content.length,join(d,'b'),null,{fetcher:async()=>new Response(null,{status:401})}),/read token required/);
 }finally{await rm(d,{recursive:true,force:true})}
});

test('read-only token probe verifies exact prior artifact without following redirect',async()=>{
 const base=example.beta_prior.application.split('-').at(-1);
 const priorRun={...build,head_sha:base};
 const old={...artifact,name:'pos-unsigned-candidate-'+base,workflow_run:{id:priorRun.id,head_sha:base}};
 const mockProvider={runs:async()=>[priorRun],jobs:async()=>[{name:'Build',status:'completed',conclusion:'success'},...['Prepare Legacy Preview Draft','Create Official Release (Draft)'].map(name=>({name,status:'completed',conclusion:'skipped'}))],artifacts:async()=>[old]};
 let n=0;
 const mock=async(url,options)=>{n++;assert.equal(options.redirect,'manual');assert.equal(options.headers.Authorization,'Bearer fixture-token');assert.ok(url.endsWith('/'+old.id+'/zip'));return new Response(null,{status:302,headers:{Location:'https://fixture.blob.core.windows.net/asset'}})};
 assert.equal(await verifyReadToken(example,'fixture-token',{provider:mockProvider,fetcher:mock}),true);assert.equal(n,1);
 await assert.rejects(verifyReadToken(example,'fixture-token',{provider:mockProvider,fetcher:async()=>new Response(null,{status:403})}),/cannot access/);
 await assert.rejects(verifyReadToken(example,'fixture-token',{provider:mockProvider,fetcher:async()=>new Response(null,{status:302,headers:{Location:'https://untrusted.example/asset'}})}),/Unapproved/);
});
