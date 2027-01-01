import {GitHubEvidenceProvider,collectCandidateEvidence,hashCandidateFile,REQUIRED,canonical} from './publisher-ci.mjs';
import {loadPlan} from './ReleasePlan.mjs';
import {chooseRoute,prepareScoped} from './Prepare-ScopedCandidate.mjs';
import {selectExactArtifact} from './tools/acceptance/pos-private-artifacts.mjs';
import {readFile,lstat,writeFile,rename,rm} from 'node:fs/promises';
import {createWriteStream} from 'node:fs';
import {createHash} from 'node:crypto';
import {Readable,Transform} from 'node:stream';
import {pipeline} from 'node:stream/promises';
import {join,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const repo='e-proo/pos',branch='pos/development',sha=b=>createHash('sha256').update(b).digest('hex');
const check=(v,m)=>{if(!v)throw Error(m)};
const exists=async p=>{try{await lstat(p);return true}catch(e){if(e.code==='ENOENT')return false;throw e}};
export function latestRequired(runs,commit){
 const required=Object.keys(REQUIRED).map(path=>runs.filter(r=>r.path===path&&r.head_sha===commit&&r.head_branch===branch&&r.head_repository?.full_name===repo&&['push','workflow_dispatch'].includes(r.event)).sort((a,b)=>b.id-a.id)[0]);
 for(const run of required.filter(Boolean))if(run.status==='completed'&&run.conclusion!=='success')throw Error('Required workflow failed: '+run.path+' ('+run.conclusion+')');
 return {ready:required.every(r=>r&&r.status==='completed'&&r.conclusion==='success'),complete:required.filter(r=>r?.conclusion==='success'&&r.status==='completed').length,total:required.length,build:required[Object.keys(REQUIRED).indexOf('.github/workflows/build-release.yml')]};
}
export async function fetchArchive(id,expected,target,token,{fetcher=fetch}={}){
 check(Number.isSafeInteger(id)&&id>0&&Number.isSafeInteger(expected)&&expected>0&&expected<=1073741824,'Invalid artifact identity');
 const uri='https://api.github.com/repos/'+repo+'/actions/artifacts/'+id+'/zip';
 const r=await fetcher(uri,{redirect:'manual',signal:AbortSignal.timeout(30000),headers:{Accept:'application/vnd.github+json','X-GitHub-Api-Version':'2022-11-28',...(token?{Authorization:'Bearer '+token}:{})}});
 if([401,403].includes(r.status))throw Error('GitHub Actions read token required for artifact download. Use a repository Actions: Read token; never share it.');
 check(r.status===302&&r.headers.has('location'),'Artifact download redirect not confirmed');
 const url=new URL(r.headers.get('location'));
 check(url.protocol==='https:'&&!url.username&&!url.password&&(url.hostname.endsWith('.blob.core.windows.net')||url.hostname.endsWith('.actions.githubusercontent.com')||url.hostname.endsWith('.githubusercontent.com')),'Unapproved artifact download origin');
 // No GitHub authorization header or credential is forwarded to the signed storage URL.
 const response=await fetcher(url,{redirect:'error',signal:AbortSignal.timeout(300000)});
 check(response.ok&&response.body,'Artifact download failed');
 const tmp=target+'.partial';
 let bytes=0;
 try{
  await pipeline(Readable.fromWeb(response.body),new Transform({transform(c,e,done){bytes+=c.length;done(bytes>expected?new Error('Artifact exceeds verified size'):null,c)}}),createWriteStream(tmp,{flags:'wx',mode:0o600}));
  check(bytes===expected,'Artifact download length differs');
  check(!(await exists(target)),'Artifact already exists');await rename(tmp,target);
 }finally{await rm(tmp,{force:true});}
}
// Read-only authorization probe of the previously accepted exact artifact.
// Do not download the archive or send credentials to the signed storage URL.
export async function verifyReadToken(plan,token,{provider=new GitHubEvidenceProvider({token}),fetcher=fetch}={}){
 check(typeof token==='string'&&token.length>0,'GitHub Actions read token required');
 const base=plan.beta_prior.application.split('-').at(-1),a=await selectExactArtifact(provider,base);
 const r=await fetcher('https://api.github.com/repos/'+repo+'/actions/artifacts/'+a.artifact_id+'/zip',{redirect:'manual',signal:AbortSignal.timeout(30000),headers:{Accept:'application/vnd.github+json','X-GitHub-Api-Version':'2022-11-28',Authorization:'Bearer '+token}});
 check(r.status===302&&r.headers.has('location'),'GitHub Actions read token cannot access the previous build artifact');
 const url=new URL(r.headers.get('location'));
 check(url.protocol==='https:'&&!url.username&&!url.password&&(url.hostname.endsWith('.blob.core.windows.net')||url.hostname.endsWith('.actions.githubusercontent.com')||url.hostname.endsWith('.githubusercontent.com')),'Unapproved artifact download origin');
 return true;
}
export async function prepare({planPath,work,localArtifact,token,pollSeconds=60,maxWaitMinutes=45,provider=new GitHubEvidenceProvider({token}),download=fetchArchive,sleep=ms=>new Promise(r=>setTimeout(r,ms))}){
 const plan=await loadPlan(planPath);
 const deadline=Date.now()+maxWaitMinutes*60000;let summary;
 for(;;){
  summary=latestRequired(await provider.runs(plan.source),plan.source);
  if(summary.ready)break;
  console.error('Waiting for exact CI: '+summary.complete+'/'+summary.total+' required workflows');
  check(Date.now()<deadline,'CI still pending. Retry the same command; no signing occurred.');
  await sleep(pollSeconds*1000);
 }
 const found=(await provider.artifacts(summary.build.id)).filter(a=>a.name==='pos-unsigned-candidate-'+plan.source);
 check(found.length===1&&!found[0].expired,'Exact CI application archive unavailable');
 const a=found[0],target=join(work,'candidate.zip');
 check(Number.isSafeInteger(a.id)&&Number.isSafeInteger(a.size_in_bytes)&&/^sha256:[a-f0-9]{64}$/.test(a.digest)&&a.size_in_bytes>0&&a.size_in_bytes<=1073741824,'Artifact identity differs');
 if(await exists(target)){
  // This also verifies an artifact supplied by the owner or Dot against independent GitHub evidence.
 }else if(localArtifact){
  const {copyFile}=await import('node:fs/promises');
  const c=await hashCandidateFile(localArtifact);
  check(c.sha256===a.digest.slice(7)&&c.bytes===a.size_in_bytes,'Supplied exact artifact hash differs');
  await copyFile(localArtifact,target,1);
 }else await download(a.id,a.size_in_bytes,target,token);
 const evidence=await collectCandidateEvidence(provider,plan.source,target);
 await writeFile(join(work,'CI-EVIDENCE.json'),canonical(evidence),{flag:'wx',mode:0o600});
 return evidence;
}
async function pins(work){
 const evidence=JSON.parse(await readFile(join(work,'CI-EVIDENCE.json'),'utf8')),plan=await loadPlan(join(work,'PLAN.json'));
 check(evidence.commit===plan.source,'Exact evidence source differs');
 const b=join(work,'exact-candidate');
 const names=['manifest.json','release.zip','build-evidence.json','sbom.cdx.json'];
 const h={};for(const n of names)h[n]=(await hashCandidateFile(join(b,n))).sha256;
 const m=JSON.parse(await readFile(join(b,'manifest.json'),'utf8')),e=JSON.parse(await readFile(join(b,'build-evidence.json'),'utf8'));
 check(m.id===plan.version+'-'+plan.source&&m.version===plan.version&&m.sequence===plan.sequence&&m.commit===plan.source&&e.source_commit===plan.source&&e.sequence===plan.sequence&&m.archive_sha256===h['release.zip']&&e.archive_sha256===h['release.zip']&&e.version===plan.version&&e.file_manifest_sha256===h['manifest.json']&&e.sbom_sha256===h['sbom.cdx.json'],'Exact inner build identity differs');
 const record={source:plan.source,artifact:evidence.artifact,...(evidence.format===2?{format:2,scoped:evidence.scoped}:{checks:evidence.checks}),manifestSha256:h['manifest.json'],archiveSha256:h['release.zip'],buildEvidenceSha256:h['build-evidence.json'],sbomSha256:h['sbom.cdx.json']};
 await writeFile(join(work,'CI-PINS.json'),canonical(record),{flag:'wx',mode:0o600});
 console.log(JSON.stringify({state:'exact_unsigned_candidate_verified',version:plan.version,sequence:plan.sequence,commit:plan.source,artifact_sha256:record.artifact.sha256,manifest_sha256:record.manifestSha256}));
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 try{
  const [mode,work,localArtifact,...rest]=process.argv.slice(2);check(!rest.length&&['prepare','pins','verify-token'].includes(mode)&&work,'Invalid candidate command');
  if(mode==='prepare'){
   const token=process.env.POS_GITHUB_READ_TOKEN,provider=new GitHubEvidenceProvider({token}),plan=await loadPlan(join(work,'PLAN.json'));
   const priorPath=process.env.POS_RELEASE_PRIOR_RECORD,prior=priorPath?JSON.parse(await readFile(priorPath,'utf8')):null;
   const checkout=process.env.POS_RELEASE_REPO,route=await chooseRoute({plan,prior,checkout,provider});
   let result;
   if(route.profile.startsWith('private-app-'))result=await prepareScoped({work,localArtifact:localArtifact||null,token,provider,prior,checkout,route,plan,php:process.env.POS_RELEASE_PHP,ini:process.env.POS_RELEASE_PHP_INI});
   else{console.error('Full acceptance selected: '+route.reason);result=await prepare({planPath:join(work,'PLAN.json'),work,localArtifact:localArtifact||null,token,provider})}
   console.log(JSON.stringify({state:'github_ci_evidence_verified',artifact:result.artifact,profile:result.format===2?result.scoped.scope.profile:'full',checks:result.format===2?result.scoped.native.jobs.length:result.checks.length}));
  }else if(mode==='verify-token'){
   const plan=await loadPlan(join(work,'PLAN.json'));await verifyReadToken(plan,process.env.POS_GITHUB_READ_TOKEN);console.log('GitHub Actions read access verified.');
  }else await pins(work);
 }catch(e){console.error('Release preparation stopped: '+e.message);process.exitCode=/Actions: Read token|evidence unavailable \(403\)|evidence unavailable \(401\)/.test(e.message)?42:1;}
}
