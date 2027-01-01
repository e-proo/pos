// Read-only exact GitHub candidate artifact collection for the disposable lab.
import {createHash} from 'node:crypto';
import {createWriteStream} from 'node:fs';
import {mkdir,readFile,rm,rename} from 'node:fs/promises';
import {Readable,Transform} from 'node:stream';
import {pipeline} from 'node:stream/promises';
import {join,resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
import {GitHubEvidenceProvider} from '../../update-gateway/publisher-ci.mjs';

const REPO='e-proo/pos',BRANCH='pos/development';
const check=(ok,message)=>{if(!ok)throw Error(message)};
const positive=v=>Number.isSafeInteger(v)&&v>0;
export async function waitExactBuild(provider,commit,{waitSeconds=480,delay=ms=>new Promise(r=>setTimeout(r,ms))}={}){
  const until=Date.now()+waitSeconds*1000;
  for(;;){
    const candidates=(await provider.runs(commit)).filter(r=>r.path==='.github/workflows/build-release.yml'&&r.head_sha===commit&&r.head_branch===BRANCH&&r.head_repository?.full_name===REPO&&r.event==='push').sort((a,b)=>b.id-a.id);
    if(candidates[0]?.status==='completed'){
      check(candidates[0].conclusion==='success','Exact build failed');
      return selectExactArtifact(provider,commit);
    }
    check(Date.now()<until,'Exact build still pending; no candidate evidence');
    await delay(10000);
  }
}
export async function selectExactArtifact(provider,commit){
  check(/^[a-f0-9]{40}$/.test(commit??''),'Missing exact source commit');
  const runs=(await provider.runs(commit)).filter(r=>r.path==='.github/workflows/build-release.yml'&&r.head_sha===commit&&r.head_branch===BRANCH&&r.head_repository?.full_name===REPO&&r.event==='push').sort((a,b)=>b.id-a.id);
  const run=runs[0];
  check(run&&positive(run.id)&&positive(run.run_attempt),'Missing authoritative candidate build');
  check(run.status==='completed'&&run.conclusion==='success','Exact build has not passed');
  const jobs=await provider.jobs(run.id);
  check(jobs.filter(j=>j.name==='Build'&&j.status==='completed'&&j.conclusion==='success').length===1,'Build job missing');
  for(const name of ['Prepare Legacy Preview Draft','Create Official Release (Draft)'])check(jobs.filter(j=>j.name===name&&j.status==='completed'&&j.conclusion==='skipped').length===1,'Unexpected legacy publication');
  const artifacts=(await provider.artifacts(run.id)).filter(a=>a.name==='pos-unsigned-candidate-'+commit);
  check(artifacts.length===1,'Missing/ambiguous artifact');
  const a=artifacts[0],expiry=Math.floor(Date.parse(a.expires_at)/1000);
  check(positive(a.id)&&positive(a.size_in_bytes)&&a.size_in_bytes<=1073741824&&!a.expired&&expiry>Math.floor(Date.now()/1000)&&/^sha256:[a-f0-9]{64}$/.test(a.digest),'Artifact expired or identity invalid');
  check(a.workflow_run?.id===run.id&&a.workflow_run?.head_sha===commit,'Artifact commit differs');
  return {commit,run_id:run.id,artifact_id:a.id,sha256:a.digest.slice(7),bytes:a.size_in_bytes,expires_at:expiry};
}
export async function downloadExactArtifact(a,target,token,fetcher=fetch){
  const r=await fetcher('https://api.github.com/repos/'+REPO+'/actions/artifacts/'+a.artifact_id+'/zip',{redirect:'manual',signal:AbortSignal.timeout(30000),headers:{Accept:'application/vnd.github+json','X-GitHub-Api-Version':'2022-11-28',Authorization:'Bearer '+token}});
  check(r.status===302&&r.headers.get('location'),'Artifact download unavailable');
  const url=new URL(r.headers.get('location'));
  check(url.protocol==='https:'&&!url.username&&!url.password&&url.port===''&&(url.hostname.endsWith('.blob.core.windows.net')||url.hostname.endsWith('.actions.githubusercontent.com')||url.hostname.endsWith('.githubusercontent.com')),'Untrusted storage redirect');
  const res=await fetcher(url,{redirect:'error',signal:AbortSignal.timeout(300000)}); // no Authorization header at storage origin
  check(res.ok&&res.body,'Artifact download failed');
  const tmp=target+'.partial';let bytes=0;const h=createHash('sha256');
  try{
    await pipeline(Readable.fromWeb(res.body),new Transform({transform(c,_,done){bytes+=c.length;h.update(c);done(bytes>a.bytes?new Error('Oversize artifact'):null,c)}}),createWriteStream(tmp,{flags:'wx',mode:0o600}));
    check(bytes===a.bytes&&h.digest('hex')===a.sha256,'Exact workflow artifact digest differs');
    await rename(tmp,target);
  }finally{await rm(tmp,{force:true});}
}
if(process.argv[1]&&pathToFileURL(resolve(process.argv[1])).href===import.meta.url){
  try{
    const [base,head,out]=process.argv.slice(2),token=process.env.GITHUB_TOKEN;
    check(process.env.GITHUB_ACTIONS==='true'&&process.env.GITHUB_REPOSITORY===REPO&&token&&out&&base!==head,'Hosted disposable lab only');
    await mkdir(out);
    const provider=new GitHubEvidenceProvider({token});
    const artifacts=[];
    for(const [name,commit] of [['base',base],['candidate',head]]){
      const a=name==='candidate'&&process.env.POS_WAIT_CANDIDATE_BUILD==='1'?await waitExactBuild(provider,commit):await selectExactArtifact(provider,commit);
      await downloadExactArtifact(a,join(out,name+'.zip'),token);
      artifacts.push(a);
    }
    console.log(JSON.stringify({format:1,state:'exact_lab_artifacts_verified',artifacts,release_authorized:false}));
  }catch(e){console.error(e.message);process.exitCode=1;}
}
