// Owner-local read-only scope selection and exact CI proof collection.
// No role key, signing, publication, or customer operation.
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {readFile,writeFile,copyFile,lstat} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {canonical,GitHubEvidenceProvider,hashCandidateFile} from './publisher-ci.mjs';
import {selectReleaseRoute} from './tools/acceptance/pos-private-release-route.mjs';
import {selectExactArtifact,downloadExactArtifact,waitExactBuild} from './tools/acceptance/pos-private-artifacts.mjs';
import {collectPrivateRehearsal} from './update-gateway/publisher-private-ci.mjs';
import {loadPlan} from './ReleasePlan.mjs';
const cwd=resolve(fileURLToPath(new URL('.',import.meta.url)));
const PATH='.github/workflows/pos-private-app-candidate.yml',repo='e-proo/pos',branch='pos/development';
const check=(b,m)=>{if(!b)throw Error(m)},sha=b=>createHash('sha256').update(b).digest('hex');
const json=async p=>JSON.parse(await readFile(p,'utf8'));
function git(root,...a){return execFileSync('git',['-C',root,...a],{encoding:'buffer',timeout:30000,maxBuffer:16*1024*1024})}
function phpJson(php,ini,path,args){try{return JSON.parse(execFileSync(php,[...(ini?['-c',ini]:[]),join(cwd,'tools','deployment',path),...args],{encoding:'utf8',timeout:120000,stdio:['ignore','pipe','pipe']}))}catch(e){throw Error('Independent local PHP verification refused '+path+': '+String(e.stderr??'').trim().slice(0,250))}}
export async function verifyPolicyPins(checkout,commit){
 const pins=await json(join(cwd,'POLICY-SHA256.json'));
 check(pins.format===1&&pins.kind==='pos-private-app-reviewed-policy'&&pins.files&&Object.keys(pins.files).length>=15&&/^[a-f0-9]{40}$/.test(pins.policy_commit??''),'Reviewed policy inventory missing');
 git(checkout,'merge-base','--is-ancestor',pins.policy_commit,commit);
 for(const [path,digest] of Object.entries(pins.files)){
  check(/^[a-zA-Z0-9_./-]+$/.test(path)&&!path.split('/').some(x=>!x||x==='..'||x==='.')&&/^[a-f0-9]{64}$/.test(digest),'Invalid policy pin');
  check(sha(git(checkout,'show',commit+':'+path))===digest,'Candidate policy differs: '+path);
 }
 return pins;
}
export async function chooseRoute({plan,prior,checkout,provider}){
 if(!prior||!checkout||prior.commit!==plan.beta_prior.application.split('-').at(-1)||prior.commit!==plan.stable_prior.application.split('-').at(-1)||prior.sequence!==plan.from_sequence_min||prior.schema!==plan.schema_from_min||prior.manifest_sha256!==plan.beta_prior.manifest)return {profile:'full',reason:'No exact independently verified prior'};
 try{
  const head=git(checkout,'rev-parse','HEAD').toString().trim();if(head!==plan.source)return {profile:'full',reason:'Checkout is not exact candidate'};
  const before=git(checkout,'rev-parse',head+'^').toString().trim();
  const route=await selectReleaseRoute({cwd:checkout,repository:repo,ref:'refs/heads/'+branch,event:'push',before,head,provider});
  if(!route.profile.startsWith('private-app-'))return route;
  const schemaMode=route.profile==='private-app-schema';
  const targets=route.schema_migrations?.map(m=>Number(/^app\/Database\/Migrations\/(\d{14})_/.exec(m.path)?.[1]))??[];
  check(plan.from_sequence_max===prior.sequence&&plan.schema_from_max===prior.schema&&
        (schemaMode?plan.migration==='schema'&&targets.length>0&&targets.every(v=>Number.isSafeInteger(v)&&v>prior.schema)&&plan.schema_to===Math.max(...targets):plan.migration==='none'&&plan.schema_to===prior.schema),'Reviewed schema compatibility differs');
  check(route.base===prior.commit&&route.base_artifact.sha256===prior.artifact_sha256,'Selected private base differs');
  const pins=await verifyPolicyPins(checkout,head);
  if(route.policy_overlay){check(route.policy_overlay.commit===pins.policy_commit&&route.policy_overlay.paths.every(p=>Object.hasOwn(pins.files,p)),'Unapproved initial tooling overlay');}
  return {...route,approved_policy_commit:pins.policy_commit};
 }catch(e){return {profile:'full',reason:String(e.message??e).slice(0,180)}}
}
async function waitScoped(provider,commit,{waitSeconds=900,sleep=ms=>new Promise(r=>setTimeout(r,ms))}={}){
 const deadline=Date.now()+waitSeconds*1000;
 for(;;){
  const exact=(await provider.runs(commit)).filter(r=>r.path===PATH&&r.head_sha===commit&&r.head_branch===branch&&r.head_repository?.full_name===repo&&r.event==='push').sort((a,b)=>b.id-a.id)[0];
  if(exact?.status==='completed'){check(exact.conclusion==='success','Exact scoped test workflow failed; do not sign');return exact}
  console.error('Waiting only for focused private application checks');
  check(Date.now()<deadline,'Focused CI still pending. Retry the same command.');
  await sleep(15000);
 }
}
export async function prepareScoped({work,localArtifact,prior,checkout,php,ini,token,provider=new GitHubEvidenceProvider({token}),route,plan}){
 check(route?.profile?.startsWith('private-app-')&&route.base===prior.commit&&route.head===plan.source,'No approved scoped candidate route');
 check(token,'GitHub repository Actions: Read token required for exact proof retrieval');
 await waitScoped(provider,plan.source);
 const a=await selectExactArtifact(provider,plan.source),file=join(work,'candidate.zip');
 if(localArtifact){const m=await hashCandidateFile(localArtifact);check(m.sha256===a.sha256&&m.bytes===a.bytes,'Supplied candidate archive differs');await copyFile(localArtifact,file,1)}
 else await downloadExactArtifact(a,file,token);
 const found=phpJson(php,ini,'pos-private-package-artifact.php',[file,a.sha256,String(a.bytes)]);
 check(found.commit===plan.source&&found.sequence===plan.sequence&&found.version===plan.version,'Package identity differs from release plan');
 const candidate={commit:found.commit,sequence:found.sequence,schema:plan.schema_to,archive_sha256:found.archive_sha256,manifest_sha256:found.manifest_sha256,artifact_sha256:found.artifact_sha256};
 const readVerifiedJson=async(artifact,entry)=>{
  const name=entry==='scope.json'?'scope-proof.zip':'native-proof.zip',target=join(work,name);
  await downloadExactArtifact(artifact,target,token);
  return phpJson(php,ini,'pos-private-proof-artifact.php',[target,artifact.sha256,String(artifact.bytes),entry]);
 };
 const proof=await collectPrivateRehearsal(provider,{checkout,base:prior,candidate,candidateFile:file,harnessCommit:plan.source,harnessBranch:branch,readVerifiedJson});
 const evidence={format:2,kind:'pos-ci-evidence',repository:repo,branch,commit:plan.source,verified_at:proof.verified_at,artifact:{id:a.artifact_id,run_id:a.run_id,name:'pos-unsigned-candidate-'+plan.source,sha256:a.sha256,bytes:a.bytes,expires_at:a.expires_at},scoped:proof};
 const context={format:1,kind:'pos-private-app-reviewed-context',base:prior,candidate,harness_commit:plan.source,harness_branch:branch,approved_scope_sha256:proof.scope_sha256,approved_policy_commit:route.approved_policy_commit};
 await writeFile(join(work,'tools','deployment','pos-private-app-reviewed-context.json'),canonical(context),{flag:'wx',mode:0o600});
 await writeFile(join(work,'CI-EVIDENCE.json'),canonical(evidence),{flag:'wx',mode:0o600});
 return evidence;
}
