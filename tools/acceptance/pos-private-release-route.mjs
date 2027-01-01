// Read-only CI routing. A private format-2 marker is only a request, never approval.
// An unavailable or uncertain scope or baseline always keeps the full gate.
import {execFileSync} from 'node:child_process';
import {pathToFileURL} from 'node:url';
import {resolve} from 'node:path';
import {exactReleaseScope,exactDevelopmentScope} from './pos-private-app-scope.mjs';
import {selectExactArtifact} from './pos-private-artifacts.mjs';
import {GitHubEvidenceProvider} from '../../update-gateway/publisher-ci.mjs';
const marker='tools/acceptance/pos-release-candidate.json';
const SHA=/^[a-f0-9]{40}$/;
const git=(cwd,...a)=>execFileSync('git',a,{cwd,encoding:'utf8',timeout:20000,maxBuffer:16*1024*1024}).trim();
const full=reason=>({profile:'full',reason,release_authorized:false});
export async function selectReleaseRoute({cwd,repository,ref,event,before,head,provider}){
  try{
    if(repository!=='e-proo/pos'||ref!=='refs/heads/pos/development'||event!=='push'||!SHA.test(before??'')||!SHA.test(head??'')||before===head)return full('Not an exact private development candidate push');
    if(git(cwd,'rev-parse','HEAD')!==head)return full('Checkout differs from exact event commit');
    const changed=git(cwd,'diff','--name-only',before,head).split('\n');
    if(!changed.includes(marker))return exactDevelopmentScope(cwd,before,head);
    if(git(cwd,'rev-parse',head+'^')!==before||changed.length!==1||changed[0]!==marker)return full('Not a single isolated release-marker commit');
    const next=JSON.parse(git(cwd,'show',head+':'+marker));
    if(next.format!==2||!SHA.test(next.base_commit??'')||!(/^[a-f0-9]{64}$/).test(next.base_artifact_sha256??''))return full('Full or malformed release request');
    const scope=exactReleaseScope(cwd,next.base_commit,head);
    if(!scope.profile.startsWith('private-app-'))return full(scope.reason??'Protected or unclassified change');
    const base=await selectExactArtifact(provider,next.base_commit);
    if(base.sha256!==next.base_artifact_sha256)return full('Previous accepted artifact no longer available or differs');
    return {...scope,base_artifact:base,release_authorized:false};
  }catch(e){return full(String(e.message??'Uncertain route').slice(0,180));}
}
if(process.argv[1]&&pathToFileURL(resolve(process.argv[1])).href===import.meta.url){
  const result=await selectReleaseRoute({cwd:process.cwd(),repository:process.env.GITHUB_REPOSITORY,ref:process.env.GITHUB_REF,event:process.env.GITHUB_EVENT_NAME,before:process.env.POS_RELEASE_BEFORE,head:process.env.GITHUB_SHA,provider:new GitHubEvidenceProvider({token:process.env.GITHUB_TOKEN})});
  console.log(JSON.stringify(result));
}
