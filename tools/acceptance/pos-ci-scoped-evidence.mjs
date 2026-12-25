// Advisory trusted exact PUSH evidence for already implemented focused suites.
// Not a required release check, does not skip existing workflows or authorize reuse.
import {execFileSync} from 'node:child_process';
import {resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
import {GitHubEvidenceProvider} from '../../update-gateway/publisher-ci.mjs';
const SHA=/^[a-f0-9]{40}$/,REPO='e-proo/pos',BRANCH='pos/development';
const PROFILES=Object.freeze({
  print:{path:'.github/workflows/pos-ci-print-projection.yml',required:['print-projection'],skipped:[],match:/^(?:tools\/acceptance\/(?:pos-print-core\.php|pos-print-core-render\.(?:cjs|py)|pos-sale-document-print\.php|pos-customer-export-visibility\.php)|\.github\/workflows\/pos-ci-print-projection\.yml)$/},
  styles:{path:'.github/workflows/pos-ci-style-assets.yml',required:['style-assets'],skipped:[],match:/^(?:public\/css\/pos-[a-z0-9-]+\.css|tools\/acceptance\/pos-ci-style-assets(?:-test)?\.mjs|\.github\/workflows\/pos-ci-style-assets\.yml)$/},
  'style-build':{path:'.github/workflows/build-release.yml',required:['Build','Validate Docker Image (no registry publication)'],skipped:['Prepare Legacy Preview Draft','Create Official Release (Draft)'],match:/$^/,steps:{Build:['Build frontend assets','Create distribution archives'],'Validate Docker Image (no registry publication)':['Build Docker image without pushing']}},
  schema:{path:'.github/workflows/pos-native-schema-focused.yml',required:['focused-schema'],skipped:[],match:/^(?:tools\/acceptance\/(?:pos56-financial-rehearsal\.py|pos-native-schema-acceptance\.ps1|pos-native-schema-console-test\.py|pos-native-schema-focused(?:-publisher|-gateway)?\.(?:ps1|php|mjs))|\.github\/workflows\/pos-native-schema-focused\.yml)$/},
  kit:{path:'.github/workflows/pos-provider-staging-kit.yml',required:['synthetic-kit'],skipped:[],match:/^(?:tools\/acceptance\/pos-provider-staging-kit(?:-test)?\.mjs|\.github\/workflows\/pos-provider-staging-kit\.yml)$/},
  impact:{path:'.github/workflows/pos-ci-impact-shadow.yml',required:['shadow','decision-gate-rehearsal'],skipped:['deliberately-skipped'],match:/^(?:tools\/acceptance\/pos-ci-(?:impact|impact-test|fingerprint|fingerprint-test|decision-rehearsal)\.py|tools\/acceptance\/pos-ci-(?:scoped-evidence|dev-check)(?:-test)?\.mjs|\.github\/workflows\/pos-ci-(?:impact-shadow|scoped-evidence)\.yml)$/}
});
const positive=v=>Number.isSafeInteger(v)&&v>0;
const safeDoc=p=>/^docs\/(?:POS-56-ACCEPTANCE|POS-56-STAGING-KIT|POS-57-TEST-STRATEGY|POS-57-IMPACT-SHADOW|POS-57-FINGERPRINT-SHADOW|POS-57-DECISION-REHEARSAL|POS-57-SCOPED-EVIDENCE)\.md$/.test(p);
export function scope(paths){
  if(!Array.isArray(paths))return {profiles:[],full_required:true};
  const used=new Set();
  for(const path of paths){
    if(typeof path!=='string'||/[\x00-\x1f\x7f\\]/.test(path)||path.split('/').some(p=>!p||p==='.'||p==='..'))return {profiles:[],full_required:true};
    if(safeDoc(path))continue;
    const matches=Object.keys(PROFILES).filter(k=>PROFILES[k].match.test(path));
    if(matches.length!==1)return {profiles:[],full_required:true};
    used.add(matches[0]);
    if(matches[0]==='styles')used.add('style-build');
  }
  // No new proof is claimed for docs-only or no changes.
  return {profiles:[...used].sort(),full_required:false};
}
export function exactPaths(base,head){
  if(!SHA.test(base??'')||!SHA.test(head??''))throw Error('Exact commits required');
  const g=(...args)=>execFileSync('git',args,{encoding:'buffer',maxBuffer:16*1024*1024,timeout:10000});
  for(const c of [base,head])if(g('rev-parse','--verify',c+'^{commit}').toString().trim()!==c)throw Error('Commit identity');
  g('merge-base','--is-ancestor',base,head);
  const fields=new TextDecoder('utf-8',{fatal:true}).decode(g('diff','--raw','-z','--no-renames',base,head,'--')).split('\0');
  if(fields.pop()!==''||fields.length%2)throw Error('Unknown diff record');
  const paths=[];
  for(let i=0;i<fields.length;i+=2){
    const m=fields[i].match(/^:([0-7]{6}) ([0-7]{6}) [a-f0-9]+ [a-f0-9]+ ([AMD])$/);
    if(!m)throw Error('Unexpected type/status');
    const [,oldMode,newMode,status]=m,isFile=x=>['100644','100755'].includes(x);
    if(!(status==='M'&&oldMode===newMode&&isFile(oldMode)||status==='A'&&oldMode==='000000'&&isFile(newMode)||status==='D'&&newMode==='000000'&&isFile(oldMode)))throw Error('Mode or type changed');
    paths.push(fields[i+1]);
  }
  return paths;
}
export async function collectScopedEvidence(provider,commit,profiles){
  if(!SHA.test(commit??'')||!profiles.length||profiles.some(k=>!Object.hasOwn(PROFILES,k))||new Set(profiles).size!==profiles.length)throw Error('Invalid scoped evidence request');
  const runs=await provider.runs(commit),report=[];
  for(const profile of profiles){
    const p=PROFILES[profile];
    const latest=runs.filter(r=>r.path===p.path&&r.head_sha===commit&&r.head_branch===BRANCH&&r.head_repository?.full_name===REPO&&r.event==='push').sort((a,b)=>b.id-a.id)[0];
    if(!latest||!positive(latest.id)||!positive(latest.run_attempt))return {state:'pending',profile,release_authorized:false,reuse_authorized:false};
    if(latest.status!=='completed')return {state:'pending',profile,release_authorized:false,reuse_authorized:false};
    if(latest.conclusion!=='success')throw Error('Latest required focused workflow failed: '+profile);
    const jobs=await provider.jobs(latest.id),map=new Map(jobs.map(j=>[j.name,j]));
    const wanted=[...p.required,...p.skipped];
    if(map.size!==jobs.length||wanted.length!==jobs.length||wanted.some(name=>!map.has(name)))throw Error('Missing, duplicated or unexpected required focused job: '+profile);
    for(const name of wanted){
      const j=map.get(name),expected=p.skipped.includes(name)?'skipped':'success';
      if(j.status!=='completed'||j.conclusion!==expected||j.run_id!==latest.id||!positive(j.id))throw Error('Required focused job not accepted: '+name);
      for(const stepName of p.steps?.[name]??[]){
        const matches=(j.steps??[]).filter(step=>step.name===stepName);
        if(matches.length!==1||matches[0].status!=='completed'||matches[0].conclusion!=='success')throw Error('Required focused build step not accepted: '+stepName);
      }
    }
    report.push({profile,run_id:latest.id,attempt:latest.run_attempt,jobs:wanted.map(name=>({name,job_id:map.get(name).id,conclusion:map.get(name).conclusion}))});
  }
  return {format:1,state:'focused_push_evidence_verified',commit,event:'push',checks:report,release_authorized:false,reuse_authorized:false,full_acceptance:false};
}
async function main(){
  const [, ,base,head]=process.argv;
  let selected;
  try{selected=scope(exactPaths(base,head));}catch{selected={profiles:[],full_required:true};}
  if(selected.full_required||!selected.profiles.length){
    console.log(JSON.stringify({state:selected.full_required?'full_coverage_required_not_evaluated':'no_focused_change',release_authorized:false,reuse_authorized:false}));return;
  }
  if(process.env.GITHUB_ACTIONS!=='true'||process.env.GITHUB_REPOSITORY!==REPO||process.env.GITHUB_REF!=='refs/heads/'+BRANCH||process.env.GITHUB_EVENT_NAME!=='push'||process.env.GITHUB_SHA!==head)throw Error('Only the exact hosted development push may collect this report');
  const provider=new GitHubEvidenceProvider({token:process.env.GITHUB_TOKEN});
  for(let i=0;i<30;i++){
    const result=await collectScopedEvidence(provider,head,selected.profiles);
    if(result.state!=='pending'){console.log(JSON.stringify(result,null,2));return;}
    if(i!==29)await new Promise(r=>setTimeout(r,15000));
  }
  throw Error('Required focused jobs not complete within bounded check; no acceptance.');
}
if(process.argv[1]&&import.meta.url===pathToFileURL(resolve(process.argv[1])).href)main().catch(e=>{console.error('Scoped evidence rejected: '+(e instanceof Error?e.message:'invalid evidence'));process.exitCode=1;});
