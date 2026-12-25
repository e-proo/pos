import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp,writeFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {createHash} from 'node:crypto';
import {REQUIRED,GitHubEvidenceProvider,collectCandidateEvidence,collectRuntimeCandidateEvidence,collectManagerCandidateEvidence,canonical} from '../publisher-ci.mjs';
const sha='a'.repeat(40),repo='e-proo/pos',branch='pos/development',now=1760000000;
function fake(bytes){
  const runs=Object.keys(REQUIRED).map((path,i)=>({id:100+i,path,head_sha:sha,head_branch:branch,head_repository:{full_name:repo},event:'push',run_attempt:1,status:'completed',conclusion:'success'}));
  const jobs=new Map(runs.map(r=>[r.id,REQUIRED[r.path].map((name,i)=>({id:r.id*100+i,run_id:r.id,name,status:'completed',conclusion:'success'}))]));
  const build=runs.at(-1);
  jobs.get(build.id).push({id:99999,run_id:build.id,name:'Prepare Legacy Preview Draft',status:'completed',conclusion:'skipped'});
  const artifacts=[{id:999,name:'pos-unsigned-candidate-'+sha,expired:false,expires_at:new Date((now+3600)*1000).toISOString(),size_in_bytes:bytes.length,digest:'sha256:'+createHash('sha256').update(bytes).digest('hex'),workflow_run:{id:build.id,head_sha:sha}}];
  return {rows:runs,jobMap:jobs,artifactRows:artifacts,runs:async()=>runs,jobs:async id=>jobs.get(id),artifacts:async()=>artifacts};
}
test('collector accepts only exact latest source, complete required job matrix and exact artifact bytes',async()=>{
 const dir=await mkdtemp(join(tmpdir(),'pos53-'));
 try{
  const file=join(dir,'candidate.zip'),bytes=Buffer.from('fixture unsigned archive');await writeFile(file,bytes);
  const p=fake(bytes),r=await collectCandidateEvidence(p,sha,file,now);
  assert.equal(r.commit,sha);assert.equal(r.checks.length,7);assert.equal(r.checks.find(c=>c.path==='.github/workflows/phpunit.yml').jobs.length,16);assert.equal(r.artifact.bytes,bytes.length);
  assert.equal(canonical(r),canonical(await collectCandidateEvidence(p,sha,file,now)));
  for(const alter of [
    x=>x.rows[0].head_sha='b'.repeat(40),x=>x.rows[0].head_branch='master',x=>x.rows[0].head_repository.full_name='different/repo',
    x=>x.rows[0].conclusion='failure',x=>x.rows.push({...x.rows[0],id:9999,status:'in_progress',conclusion:null}),
    x=>x.jobMap.get(x.rows[0].id).pop(),x=>x.jobMap.get(x.rows[0].id)[0].conclusion='skipped',
    x=>x.jobMap.get(x.rows.at(-1).id).at(-1).conclusion='success',
    x=>x.artifactRows[0].expired=true,x=>x.artifactRows[0].digest='sha256:'+'0'.repeat(64),x=>x.artifactRows[0].workflow_run.head_sha='b'.repeat(40)
  ]){const bad=fake(bytes);alter(bad);await assert.rejects(collectCandidateEvidence(bad,sha,file,now));}
  await writeFile(file,'wrong artifact');await assert.rejects(collectCandidateEvidence(p,sha,file,now));
 }finally{await rm(dir,{recursive:true,force:true});}
});
test('GitHub REST provider only fixed HTTPS GET, refuses redirects, incomplete results and no token in evidence',async()=>{
 let requests=[];
 const provider=new GitHubEvidenceProvider({token:'fixture-only-never-printed',fetcher:async(url,opts)=>{requests.push({url,opts});return Response.json({total_count:1,workflow_runs:[]});}});
 await assert.rejects(provider.runs(sha),/Incomplete/);
 await assert.rejects(provider.get('/arbitrary'));
 assert.equal(requests.length,1);assert.ok(requests[0].url.startsWith('https://api.github.com/repos/e-proo/pos/actions/runs?'));
 assert.equal(requests[0].opts.method,'GET');assert.equal(requests[0].opts.redirect,'error');
});

test('candidate request marker accepts explicit constrained version/sequence and rejects command injection',async()=>{
 const {execFileSync}=await import('node:child_process');
 const dir=await mkdtemp(join(tmpdir(),'pos53-marker-'));
 try{
  const file=join(dir,'marker.json'),script=new URL('../../tools/deployment/pos-candidate-request.mjs',import.meta.url);
  const valid={format:1,nonce:'a'.repeat(32),sequence:2,version:'3.4.5-beta.2'};
  await writeFile(file,JSON.stringify(valid));
  assert.equal(execFileSync(process.execPath,[script.pathname,file],{encoding:'utf8'}),'requested=true\nversion=3.4.5-beta.2\nsequence=2\n');
  for(const value of [{...valid,version:'3.4.5\nBAD=x'},{...valid,sequence:-1},{...valid,nonce:'x'},{...valid,extra:'unwanted'}]){
    await writeFile(file,JSON.stringify(value));assert.throws(()=>execFileSync(process.execPath,[script.pathname,file],{stdio:'ignore'}));
  }
 }finally{await rm(dir,{recursive:true,force:true});}
});

test('runtime collector binds accepted exact-head native/foundation and component artifact',async()=>{
 const dir=await mkdtemp(join(tmpdir(),'pos55-runtime-review-'));
 try{
  const file=join(dir,'component.zip'),bytes=Buffer.from('exact disposable runtime candidate');await writeFile(file,bytes);
  const make=()=>{const p=fake(bytes),native=p.rows.find(r=>r.path==='.github/workflows/pos-native-windows-integration.yml');p.jobMap.get(native.id).push({id:native.id*100+99,run_id:native.id,name:'center-primitives',status:'completed',conclusion:'success'});p.artifactRows[0].name='pos-runtime-review-candidate-'+sha+'-php';p.artifactRows[0].workflow_run.id=native.id;return p;};
  const p=make(),r=await collectRuntimeCandidateEvidence(p,sha,'php',file,now);
  assert.equal(r.kind,'pos-runtime-ci-evidence');assert.equal(r.artifact.bytes,bytes.length);assert.equal(r.artifact.name,'pos-runtime-review-candidate-'+sha+'-php');
  await assert.rejects(collectRuntimeCandidateEvidence(p,sha,'mariadb',file,now));
  const broken=make();broken.rows.find(r=>r.path==='.github/workflows/pos-native-windows-integration.yml').conclusion='failure';await assert.rejects(collectRuntimeCandidateEvidence(broken,sha,'php',file,now));
  const bad=make();bad.artifactRows[0].digest='sha256:'+'0'.repeat(64);await assert.rejects(collectRuntimeCandidateEvidence(bad,sha,'php',file,now));
 }finally{await rm(dir,{recursive:true,force:true});}
});

test('manager collector binds exact tested native manager sequence and rejects cross-role artifact',async()=>{
 const dir=await mkdtemp(join(tmpdir(),'pos56-manager-review-'));
 try{
  const file=join(dir,'manager.zip'),bytes=Buffer.from('disposable manager candidate');await writeFile(file,bytes);
  const p=fake(bytes),native=p.rows.find(r=>r.path==='.github/workflows/pos-native-windows-integration.yml');
  p.jobMap.get(native.id).push({id:native.id*100+99,run_id:native.id,name:'center-primitives',status:'completed',conclusion:'success'});
  p.artifactRows[0].name='pos-manager-review-candidate-'+sha+'-2';p.artifactRows[0].workflow_run.id=native.id;
  const result=await collectManagerCandidateEvidence(p,sha,2,file,now);
  assert.equal(result.kind,'pos-manager-ci-evidence');assert.equal(result.artifact.name,'pos-manager-review-candidate-'+sha+'-2');
  for(const seq of [0,1,3,2.5,2147483648])await assert.rejects(collectManagerCandidateEvidence(p,sha,seq,file,now));
  await assert.rejects(collectRuntimeCandidateEvidence(p,sha,'php',file,now));
  p.artifactRows[0].digest='sha256:'+'0'.repeat(64);await assert.rejects(collectManagerCandidateEvidence(p,sha,2,file,now));
 }finally{await rm(dir,{recursive:true,force:true});}
});
