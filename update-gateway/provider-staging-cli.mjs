// Administrator workstation only. Nothing executes on import. This command
// never provisions resources, signs, or targets a production deployment.
// Provider credentials and role token come only from the process environment.
import {lstat,readFile,readdir,realpath} from 'node:fs/promises';
import {resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {PublisherAuthority} from './publisher-authority.mjs';
import {stagingMarker,selectStagingRoute} from './provider-staging.mjs';
import {sha256} from './core.mjs';
const hex=/^[a-f0-9]{64}$/,Id=/^[a-zA-Z0-9_-]{1,100}$/;
const requireTrue=v=>{if(!v)throw Error('staging administrator input rejected');};
function exactKeys(value,keys){return value&&typeof value==='object'&&!Array.isArray(value)&&Object.keys(value).sort().join(',')===keys.sort().join(',');}
async function folder(path){
  const p=resolve(path),s=await lstat(p);requireTrue(s.isDirectory()&&!s.isSymbolicLink());return realpath(p);
}
async function regular(path,max){
  const p=resolve(path),s=await lstat(p);requireTrue(s.isFile()&&!s.isSymbolicLink()&&s.size>0&&s.size<=max);
  const data=await readFile(p);requireTrue(data.length===s.size);return data;
}
export function parseStagingConfig(value){
  const base=['format','mode','accountId','databaseId','bucketName','stageId','origin','betaRootPin'];
  const workersDev=exactKeys(value,[...base,'routeMode','workersDevAccount'])&&value.routeMode==='workers-dev-staging';
  requireTrue((exactKeys(value,base)||workersDev)&&value.format===1&&value.mode==='provider-staging');
  requireTrue(/^[a-f0-9]{32}$/.test(value.accountId)&&/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/.test(value.databaseId)&&/^pos-staging-[a-z0-9][a-z0-9-]{1,44}[a-z0-9]$/.test(value.bucketName));
  requireTrue(typeof value.stageId==='string'&&value.stageId.length===64&&hex.test(value.stageId)&&typeof value.betaRootPin==='string'&&value.betaRootPin.length===64&&hex.test(value.betaRootPin));
  const route=selectStagingRoute(value.stageId,value.origin,value.routeMode,value.workersDevAccount);
  requireTrue(workersDev?route.kind==='workers-dev-staging'&&route.account===value.workersDevAccount:route.kind==='custom-domain');
  return Object.freeze({...value});
}
// Public-config-only renderer; no SDK, provider credentials or deployment.
export function renderStagingWorkerConfig(value){
  const v=parseStagingConfig(value),host=new URL(v.origin).hostname;
  const name='pos-staging-'+v.stageId.slice(0,16);
  const workersDev=v.routeMode==='workers-dev-staging';
  return {
    name,main:'provider-staging.mjs',compatibility_date:'2026-12-01',account_id:v.accountId,
    workers_dev:workersDev,preview_urls:false,routes:workersDev?[]:[{pattern:host,custom_domain:true,previews_enabled:false}],
    vars:{POS_GATEWAY_MODE:'provider-staging',POS_STAGING_ORIGIN:v.origin,POS_STAGING_ID:v.stageId,POS_STAGING_BETA_ROOT_PIN:v.betaRootPin,
      ...(workersDev?{POS_STAGING_ROUTE_MODE:'workers-dev-staging',POS_STAGING_WORKERS_DEV_ACCOUNT:v.workersDevAccount}:{})},
    d1_databases:[{binding:'STAGING_DB',database_name:name,database_id:v.databaseId}],
    r2_buckets:[{binding:'STAGING_PACKAGES',bucket_name:v.bucketName}]
  };
}
// Identity/marker plan only: output exact SQL with bound public values;
// no mutation, no credentials, no automatic initialization of any resource.
export async function renderStagingIdentityPlan(value,pins){
  const v=parseStagingConfig(value);
  requireTrue(exactKeys(pins,['review_pin','owner_pin','beta_root_pin','stable_root_pin'])&&Object.values(pins).every(x=>hex.test(x))&&new Set(Object.values(pins)).size===4&&pins.beta_root_pin===v.betaRootPin);
  const marker=stagingMarker(v),marker_sha=await sha256(marker);
  return {format:1,mode:'provider-staging',commercial:false,
    only_after_verified_empty_dedicated_resources:true,
    accountId:v.accountId,databaseId:v.databaseId,bucketName:v.bucketName,stageId:v.stageId,
    schema_files:['schema.sql','provider-staging-schema.sql'],
    identity_batch:[
      {sql:'INSERT INTO publisher_policy VALUES(1,?,?,?,?)',params:[pins.review_pin,pins.owner_pin,pins.beta_root_pin,pins.stable_root_pin]},
      {sql:'INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)',params:[v.stageId,v.origin,marker_sha,v.betaRootPin]}],
    marker:{key:'pos-staging/identity.json',content:marker,sha256:marker_sha,only_if_absent:true}
  };
}
async function loadReviewedBundle(path,{betaAcceptance=false,allowExtension=true}={}){
  const root=await folder(path),names=(await readdir(root)).sort();
  requireTrue(names.includes('catalog.json'));
  const catalog=await regular(join(root,'catalog.json'),1024*1024);
  const dirs=names.filter(n=>n!=='catalog.json').sort((a,b)=>Number(a.slice(1))-Number(b.slice(1)));
  requireTrue(dirs.length>=1&&dirs.length<=16&&dirs.every((n,i)=>n==='p'+i));
  const entries=[];let total=catalog.length;
  for(const name of dirs){
    const dir=await folder(join(root,name)),inventory=(await readdir(dir)).sort();
    const base=['ci.json','decision.json','artifact.zip','package.json','manifest.json','release.zip'];
    const roles=[['build-evidence.json','sbom.cdx.json'],['runtime-acceptance.json'],['manager-acceptance.json']];
    const attached=roles.filter(files=>files.every(f=>inventory.includes(f)));
    requireTrue(attached.length===1);
    const extension=allowExtension&&inventory.includes('extension.json')&&inventory.includes('prior-catalog.json');
    const expected=[...base,...attached[0],...(extension?['extension.json','prior-catalog.json']:[]),...(betaAcceptance?['beta-proof.json']:[])].sort();
    requireTrue(inventory.join(',')===expected.join(','));
    const files={};
    for(const file of expected){const max=file.endsWith('.zip')?512*1024*1024:16*1024*1024;const bytes=await regular(join(dir,file),max);total+=bytes.length;requireTrue(total<=768*1024*1024);files[file]=bytes;}
    entries.push({ci:files['ci.json'],decision:files['decision.json'],artifact:files['artifact.zip'],package:files['package.json'],manifest:files['manifest.json'],archive:files['release.zip'],
      ...(files['build-evidence.json']?{buildEvidence:files['build-evidence.json'],sbom:files['sbom.cdx.json']}:files['runtime-acceptance.json']?{runtimeAcceptance:files['runtime-acceptance.json']}:{managerAcceptance:files['manager-acceptance.json']}),
      ...(betaAcceptance?{beta:files['beta-proof.json']}:{}),
      ...(extension?{extension:files['extension.json'],priorCatalog:files['prior-catalog.json'],priorCount:dirs.length}:{})});
  }
  return {catalog,entries};
}
export async function loadStagingBundle(path){return loadReviewedBundle(path);}
export async function loadPrivatePilotBundle(path,channel){
  requireTrue(channel==='beta'||channel==='stable');
  return loadReviewedBundle(path,{betaAcceptance:channel==='stable',allowExtension:false});
}
export function parseAction(args){
  // CONFIG_JSON PUBLIC_KEYS_DIR ACTION [args] --confirm-staging
  requireTrue(Array.isArray(args)&&args.length>=3);
  const [config,keys,action,...rest]=args;
  const expected={preflight:0,status:2,'status-catalog':2,draft:1,approve:2,publish:1,withdraw:1};
  requireTrue(Object.hasOwn(expected,action));
  const mutate=!['preflight','status','status-catalog'].includes(action);requireTrue(rest.length===expected[action]+(mutate?1:0)&&(!mutate||rest.at(-1)==='--confirm-staging'));
  const params=rest.slice(0,expected[action]);
  if(['approve','publish','withdraw'].includes(action))requireTrue(Id.test(params[0]));
  if(action==='approve')requireTrue(hex.test(params[1]));
  if(action==='status'||action==='status-catalog')requireTrue((action==='status'?Id:hex).test(params[0])&&['builder','approver','publisher'].includes(params[1]));
  return {config,keys,action,params};
}
export async function runStaging(args,env=process.env,{open=cfg=>PublisherAuthority.openProviderStaging(cfg)}={}){
  const {config,keys,action,params}=parseAction(args);
  const publicDir=await folder(keys),value=parseStagingConfig(JSON.parse(await regular(config,16*1024)));
  const provider={...value,token:env.POS_STAGING_D1_TOKEN,accessKeyId:env.POS_STAGING_R2_ACCESS_KEY,secretAccessKey:env.POS_STAGING_R2_SECRET_KEY};
  requireTrue(typeof provider.token==='string'&&typeof provider.accessKeyId==='string'&&typeof provider.secretAccessKey==='string');
  const read=n=>regular(join(publicDir,n),1024*1024);
  const [reviewPem,ownerPem,betaRoot,stableRoot]=await Promise.all(['review.pem','owner.pem','beta-root.json','stable-root.json'].map(read));
  const roles={draft:'BUILDER',approve:'APPROVER',publish:'PUBLISHER',withdraw:'PUBLISHER'};
  const role=['status','status-catalog'].includes(action)?params[1].toUpperCase():roles[action];
  const token=action==='preflight'?null:env['POS_STAGING_'+role+'_TOKEN'];
  requireTrue(action==='preflight'||hex.test(token??''));
  // Validate the complete local bundle before contacting a provider.
  const bundle=action==='draft'?await loadStagingBundle(params[0]):null;
  const authority=await open({provider,reviewPem,ownerPem,betaRoot,stableRoot});
  try{
    if(action==='preflight')return {state:'staging_resource_identity_confirmed',mode:'provider-staging',commercial:false};
    if(action==='status'||action==='status-catalog')return authority.inspect(token,params[1],action==='status'?'release':'catalog',params[0]);
    if(action==='draft'){
      const d=await authority.draft(token,'beta',bundle);return {state:'drafted',release:d.release,digest:d.digest,commercial:false};
    }
    await authority[action](token,...params);
    return {state:{approve:'approved',publish:'published_staging_only',withdraw:'withdrawn'}[action],release:params[0],commercial:false};
  }finally{authority.close();}
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
  try{
    const args=process.argv.slice(2);
    if(args.length===2&&args[0]==='render-worker-config')console.log(JSON.stringify(renderStagingWorkerConfig(JSON.parse(await regular(args[1],16*1024))),null,2));
    else if(args.length===3&&args[0]==='render-identity-plan')console.log(JSON.stringify(await renderStagingIdentityPlan(JSON.parse(await regular(args[1],16*1024)),JSON.parse(await regular(args[2],16*1024))),null,2));
    else console.log(JSON.stringify(await runStaging(args)));
  }
  catch{console.error('Staging operation not confirmed. Validate input and inspect the remote state before any retry. No production operation is supported.');process.exitCode=1;}
}
