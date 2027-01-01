// Publisher workstation only: read-only GitHub evidence collection.
// Not part of the download Worker or application/manager payload.
import {createHash} from 'node:crypto';
import {createReadStream} from 'node:fs';
import {lstat} from 'node:fs/promises';
const REPO='e-proo/pos',BRANCH='pos/development';
const SHA=/^[a-f0-9]{40}$/;
const HEX=/^[a-f0-9]{64}$/;
const PHP=['8.2','8.3','8.4','8.5'];
export const REQUIRED=Object.freeze({
  '.github/workflows/phpunit.yml':PHP.flatMap(p=>['mariadb:10.6','mariadb:10.11','mysql:8.0','mysql:8.4'].map(db=>'PHP '+p+' / '+db+' Tests')),
  '.github/workflows/main.yml':PHP.map(p=>'PHP '+p+' Style (no new legacy debt)'),
  '.github/workflows/php-linter.yml':['Rector',...PHP.map(p=>'PHP Lint '+p)],
  '.github/workflows/pos-windows-deployment.yml':['package-and-journal (windows-latest)','package-and-journal (ubuntu-24.04)'],
  '.github/workflows/pos-native-windows-integration.yml':['native-install'],
  '.github/workflows/pos-update-gateway.yml':['isolated-gateway'],
  '.github/workflows/build-release.yml':['Build','Validate Docker Image (no registry publication)']
});
const OPTIONAL_SKIPPED=new Set(['Prepare Legacy Preview Draft','Create Official Release (Draft)']);
const requireThat=(v,m)=>{if(!v)throw Error(m);};
const positive=v=>Number.isSafeInteger(v)&&v>0;
export const canonical=v=>{
  if(v===null||typeof v==='boolean'||typeof v==='string')return JSON.stringify(v);
  if(Number.isSafeInteger(v))return String(v);
  if(Array.isArray(v))return '['+v.map(canonical).join(',')+']';
  if(v&&typeof v==='object'&&Object.getPrototypeOf(v)===Object.prototype)return '{'+Object.keys(v).sort().map(k=>JSON.stringify(k)+':'+canonical(v[k])).join(',')+'}';
  throw Error('Noncanonical evidence value');
};
export class GitHubEvidenceProvider {
  constructor({token,fetcher=fetch}={}){this.token=token;this.fetcher=fetcher;}
  async get(path) {
    // Only fixed read-only GitHub REST endpoints; no arbitrary URL supplied
    // by evidence, no redirect, never output credential or response body on error.
    requireThat(/^\/repos\/e-proo\/pos\/actions\/(runs\?head_sha=[a-f0-9]{40}&per_page=100|runs\/\d+\/(jobs|artifacts)\?per_page=100)$/.test(path),'Invalid GitHub evidence path');
    const response=await this.fetcher('https://api.github.com'+path,{method:'GET',redirect:'error',signal:AbortSignal.timeout(30000),headers:{Accept:'application/vnd.github+json','X-GitHub-Api-Version':'2022-11-28',...(this.token?{Authorization:'Bearer '+this.token}:{})}});
    requireThat(response.ok,'GitHub evidence unavailable ('+response.status+')');
    return response.json();
  }
  async runs(sha){const v=await this.get('/repos/'+REPO+'/actions/runs?head_sha='+sha+'&per_page=100');requireThat(Array.isArray(v.workflow_runs)&&v.total_count===v.workflow_runs.length,'Incomplete GitHub run list');return v.workflow_runs;}
  async jobs(id){requireThat(positive(id),'Invalid run');const v=await this.get('/repos/'+REPO+'/actions/runs/'+id+'/jobs?per_page=100');requireThat(Array.isArray(v.jobs)&&v.total_count===v.jobs.length,'Incomplete GitHub job list');return v.jobs;}
  async artifacts(id){requireThat(positive(id),'Invalid run');const v=await this.get('/repos/'+REPO+'/actions/runs/'+id+'/artifacts?per_page=100');requireThat(Array.isArray(v.artifacts)&&v.total_count===v.artifacts.length,'Incomplete artifact list');return v.artifacts;}
}
export async function hashCandidateFile(path) {
  const s=await lstat(path);requireThat(s.isFile()&&!s.isSymbolicLink()&&s.size>0&&s.size<=1073741824,'Invalid candidate artifact file');
  const h=createHash('sha256');let bytes=0;
  for await(const chunk of createReadStream(path)){bytes+=chunk.length;h.update(chunk);}
  requireThat(bytes===s.size,'Candidate artifact changed during read');return {sha256:h.digest('hex'),bytes};
}
// Positive acceptance requires the latest exact-head run for every required
// workflow, *all* expected job names and only explicitly allowed skips.
export async function collectCandidateEvidence(provider,commit,artifactFile,now=Math.floor(Date.now()/1000)){
  requireThat(typeof commit==='string'&&SHA.test(commit)&&Number.isSafeInteger(now),'Invalid source commit');
  const runs=await provider.runs(commit),checks=[];
  for(const [path,expected] of Object.entries(REQUIRED)){
    const candidates=runs.filter(r=>r.path===path&&r.head_sha===commit&&r.head_branch===BRANCH&&r.head_repository?.full_name===REPO&&['push','workflow_dispatch'].includes(r.event)).sort((a,b)=>b.id-a.id);
    const latest=candidates[0];
    requireThat(latest&&positive(latest.id)&&positive(latest.run_attempt)&&latest.status==='completed'&&latest.conclusion==='success','Required workflow not accepted: '+path);
    const jobs=await provider.jobs(latest.id);
    requireThat(new Set(jobs.map(j=>j.name)).size===jobs.length,'Duplicate job identity');
    const names=new Set(jobs.map(j=>j.name));
    for(const name of expected)requireThat(names.has(name),'Required job missing: '+name);
    for(const j of jobs) {
      requireThat(positive(j.id)&&j.run_id===latest.id&&j.status==='completed','Incomplete job identity');
      if(path==='.github/workflows/build-release.yml'&&OPTIONAL_SKIPPED.has(j.name))requireThat(j.conclusion==='skipped','Unexpected release publication path');
      else requireThat(j.conclusion==='success','Nonpassing job: '+j.name);
    }
    checks.push({path,run_id:latest.id,attempt:latest.run_attempt,jobs:jobs.map(j=>({id:j.id,name:j.name,conclusion:j.conclusion})).sort((a,b)=>a.name.localeCompare(b.name,'en'))});
  }
  const run=checks.find(c=>c.path==='.github/workflows/build-release.yml').run_id;
  const artifacts=(await provider.artifacts(run)).filter(a=>a.name==='pos-unsigned-candidate-'+commit);
  requireThat(artifacts.length===1,'Exact unsigned candidate artifact not available');
  const art=artifacts[0],expires=Math.floor(Date.parse(art.expires_at)/1000);
  requireThat(positive(art.id)&&art.expired===false&&expires>now&&positive(art.size_in_bytes)&&typeof art.digest==='string'&&art.digest.startsWith('sha256:')&&HEX.test(art.digest.slice(7)),'Invalid candidate artifact metadata');
  if(art.workflow_run)requireThat(art.workflow_run.id===run&&art.workflow_run.head_sha===commit,'Artifact source mismatch');
  const file=await hashCandidateFile(artifactFile);
  requireThat(file.sha256===art.digest.slice(7)&&file.bytes===art.size_in_bytes,'Downloaded candidate artifact checksum or size mismatch');
  return {format:1,kind:'pos-ci-evidence',repository:REPO,branch:BRANCH,commit,verified_at:now,artifact:{id:art.id,run_id:run,name:art.name,sha256:file.sha256,bytes:file.bytes,expires_at:expires},checks};
}

// Runtime artifacts are uploaded only after native actual component tests.
// The verifier still inspects their exact signed component data, and no
// reviewer key or owner/publisher key is used in this read-only collector.
export async function collectRuntimeCandidateEvidence(provider,commit,component,artifactFile,now=Math.floor(Date.now()/1000)){
  requireThat(typeof commit==='string'&&SHA.test(commit)&&['php','apache','mariadb','vc','apache-php'].includes(component)&&Number.isSafeInteger(now),'Invalid runtime evidence request');
  return collectNativeRoleEvidence(provider,commit,'runtime',component,artifactFile,now);
}

export async function collectManagerCandidateEvidence(provider,commit,sequence,artifactFile,now=Math.floor(Date.now()/1000)){
  requireThat(typeof commit==='string'&&SHA.test(commit)&&Number.isSafeInteger(sequence)&&sequence>1&&sequence<=2147483647&&Number.isSafeInteger(now),'Invalid manager evidence request');
  return collectNativeRoleEvidence(provider,commit,'manager',String(sequence),artifactFile,now);
}

async function collectNativeRoleEvidence(provider,commit,kind,identity,artifactFile,now){
  const runs=await provider.runs(commit);
  const verified=async(path,required)=>{
    const latest=runs.filter(r=>r.path===path&&r.head_sha===commit&&r.head_branch===BRANCH&&r.head_repository?.full_name===REPO&&['push','workflow_dispatch'].includes(r.event)).sort((a,b)=>b.id-a.id)[0];
    requireThat(latest&&positive(latest.id)&&positive(latest.run_attempt)&&latest.status==='completed'&&latest.conclusion==='success','Native workflow not accepted: '+path);
    const jobs=await provider.jobs(latest.id),names=new Set(jobs.map(j=>j.name));
    requireThat(jobs.length===names.size&&required.every(name=>names.has(name)),'Required native job missing/duplicated');
    for(const j of jobs)requireThat(positive(j.id)&&j.run_id===latest.id&&j.status==='completed'&&j.conclusion==='success','Native job did not pass: '+j.name);
    return {run:latest,jobs};
  };
  const native=await verified('.github/workflows/pos-native-windows-integration.yml',['native-install','center-primitives']);
  const foundation=await verified('.github/workflows/pos-windows-deployment.yml',['package-and-journal (windows-latest)','package-and-journal (ubuntu-24.04)']);
  const name='pos-'+kind+'-review-candidate-'+commit+'-'+identity;
  const artifacts=(await provider.artifacts(native.run.id)).filter(a=>a.name===name);
  requireThat(artifacts.length===1,'Exact native accepted role artifact unavailable');
  const a=artifacts[0],expires=Math.floor(Date.parse(a.expires_at)/1000);
  requireThat(positive(a.id)&&a.expired===false&&expires>now&&positive(a.size_in_bytes)&&typeof a.digest==='string'&&a.digest.startsWith('sha256:')&&HEX.test(a.digest.slice(7)),'Invalid native role artifact identity');
  if(a.workflow_run)requireThat(a.workflow_run.id===native.run.id&&a.workflow_run.head_sha===commit,'Native role artifact source mismatch');
  const local=await hashCandidateFile(artifactFile);
  requireThat(local.bytes===a.size_in_bytes&&local.sha256===a.digest.slice(7),'Downloaded native role review artifact checksum/size differs');
  return {format:1,kind:'pos-'+kind+'-ci-evidence',repository:REPO,branch:BRANCH,commit,verified_at:now,native_run_id:native.run.id,native_job_id:native.jobs.find(j=>j.name==='native-install').id,native_conclusion:'success',foundation_run_id:foundation.run.id,foundation_conclusion:'success',artifact:{id:a.id,run_id:native.run.id,name,bytes:local.bytes,sha256:local.sha256,expires_at:expires}};
}
