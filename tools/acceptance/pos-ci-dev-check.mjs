// Local developer convenience only. No CI approval, cache reuse, release,
// network provisioning, real DB tests, installation, or automatic dependency install.
import {execFileSync,spawnSync} from 'node:child_process';
import {lstatSync,mkdtempSync,realpathSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
import {scope,exactPaths} from './pos-ci-scoped-evidence.mjs';
const git=(cwd,...args)=>execFileSync('git',args,{cwd,encoding:'buffer',maxBuffer:16*1024*1024,timeout:10000});
const decode=bytes=>new TextDecoder('utf-8',{fatal:true}).decode(bytes);
const nul=bytes=>{const fields=decode(bytes).split('\0');if(fields.pop()!=='')throw Error('Unterminated Git records');return fields;};
const posPath=p=>typeof p==='string'&&!/[\x00-\x1f\x7f\\]/.test(p)&&p.split('/').every(x=>x&&x!=='.'&&x!=='..');
const node=process.execPath,python=process.platform==='win32'?'python':'python3';
const commands=Object.freeze({
  impact:[[python,'tools/acceptance/pos-ci-impact-test.py'],[python,'tools/acceptance/pos-ci-fingerprint-test.py'],[node,'--test','tools/acceptance/pos-ci-scoped-evidence-test.mjs','tools/acceptance/pos-ci-dev-check-test.mjs']],
  styles:[[node,'--test','tools/acceptance/pos-ci-style-assets-test.mjs'],[node,'tools/acceptance/pos-ci-style-assets.mjs']],
  print:[['php','tools/acceptance/pos-sale-document-print.php'],['php','tools/acceptance/pos-customer-export-visibility.php'],[python,'tools/acceptance/pos-print-core-render.py']],
  kit:[[node,'--test','tools/acceptance/pos-provider-staging-kit-test.mjs']],
  schema:[],
  'style-build':[]
});
const workflows=Object.freeze({
  impact:'pos-ci-impact-shadow.yml',styles:'pos-ci-style-assets.yml',print:'pos-ci-print-projection.yml',kit:'pos-provider-staging-kit.yml',schema:'pos-native-schema-focused.yml','style-build':'build-release.yml'
});
export function workingPaths(cwd){
  if(git(cwd,'ls-files','--unmerged','-z').length)throw Error('Unmerged index');
  const fields=nul(git(cwd,'diff','--raw','-z','--no-renames','HEAD','--'));
  if(fields.length%2)throw Error('Unexpected diff records');
  const found=new Set(),ordinary=x=>x==='100644'||x==='100755';
  for(let i=0;i<fields.length;i+=2){
    const m=fields[i].match(/^:([0-7]{6}) ([0-7]{6}) [a-f0-9]+ [a-f0-9]+ ([AMD])$/),p=fields[i+1];
    if(!m||!posPath(p))throw Error('Unknown working diff');
    const [,a,b,status]=m;
    if(!(status==='M'&&a===b&&ordinary(a)||status==='A'&&a==='000000'&&ordinary(b)||status==='D'&&b==='000000'&&ordinary(a)))throw Error('Working mode/type changed');
    if(status!=='D'&&!lstatSync(join(cwd,p)).isFile())throw Error('Nonregular working file');
    found.add(p);
  }
  for(const p of nul(git(cwd,'ls-files','--others','--exclude-standard','-z'))){
    if(!posPath(p)||!lstatSync(join(cwd,p)).isFile())throw Error('Nonregular untracked file');
    found.add(p);
  }
  return [...found].sort();
}
export function plan(paths){
  const s=scope(paths),profiles=s.profiles;
  const local=s.full_required?[]:profiles.flatMap(profile=>commands[profile].map(argv=>({profile,argv})));
  return {format:1,kind:'local_developer_plan',state:s.full_required?'full_coverage_required':profiles.length?'focused_smoke_available':'no_new_focused_check',full_required:s.full_required,profiles,
    local_checks:local,required_ci:profiles.map(profile=>({profile,path:'.github/workflows/'+workflows[profile]})),
    existing_ci_policy_unchanged:true,full_acceptance:false,release_authorized:false,reuse_authorized:false};
}
function runLocal(p,cwd){
  if(p.full_required)throw Error('Unknown/shared change: no automatic focused execution. Use full CI or review the affected integration suites.');
  if(!p.local_checks.length)return {state:'no_local_checks',passed:0};
  const temp=mkdtempSync(join(tmpdir(),'pos-dev-print-'));
  let passed=0;
  try{
    for(const check of p.local_checks){
      const [cmd,...args]=check.argv;
      // Only the fixed allowlisted command table can be executed; never shell input.
      const exe=cmd==='php'?(process.env.POS_PHP||'php'):cmd;
      const result=spawnSync(exe,args,{cwd,stdio:['ignore','inherit','inherit'],shell:false,timeout:180000,
        env:{...process.env,POS_PRINT_CORE_OUTPUT:temp,POS_PHP:process.env.POS_PHP||'php'}});
      if(result.error||result.status!==0)throw Error('Local smoke did not pass: '+check.profile);
      passed++;
    }
    return {state:'local_smoke_passed_not_acceptance',passed};
  }finally{rmSync(temp,{recursive:true,force:true});}
}
function main(args){
  const run=args.at(-1)==='--run-local';
  if(run)args=args.slice(0,-1);
  const cwd=realpathSync(process.cwd()),root=realpathSync(decode(git(cwd,'rev-parse','--show-toplevel')).trim());
  if(cwd!==root)throw Error('Run from the repository root.');
  let paths,source;
  if(!args.length||args.length===1&&args[0]==='--working-tree'){
    source='working-tree-advisory';
    try{paths=workingPaths(cwd);}catch{paths=null;}
  }else if(args.length===3&&args[0]==='--commits'){
    source='committed-diff-advisory';
    try{
      paths=exactPaths(args[1],args[2]);
      if(run&&(decode(git(cwd,'rev-parse','HEAD')).trim()!==args[2]||workingPaths(cwd).length))throw Error('Local checkout not exact clean HEAD');
    }catch{paths=null;}
  }else throw Error('Usage: node tools/acceptance/pos-ci-dev-check.mjs [--working-tree | --commits BASE_SHA HEAD_SHA] [--run-local]');
  const result={...plan(paths),source};
  console.log(JSON.stringify(result,null,2));
  if(run)console.log(JSON.stringify(runLocal(result,cwd)));
}
if(process.argv[1]&&import.meta.url===pathToFileURL(resolve(process.argv[1])).href)try{main(process.argv.slice(2));}catch(e){console.error(e.message);process.exitCode=1;}
