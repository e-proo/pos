// Separate supervisor workstation, no deployment or automatic migration.
// Render a public reviewed plan or execute authenticated, channel-scoped
// publication operations only after the reviewed pilot identity is live.
import {readFile,lstat,realpath} from 'node:fs/promises';
import {resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {privatePilotIdentity,pilotMarker,pilotMarkerKey} from './provider-private-pilot.mjs';
import {renderStableEnrollmentPlan} from './provider-stable-enrollment-plan.mjs';
import {loadPrivatePilotBundle} from './provider-staging-cli.mjs';
import {PublisherAuthority} from './publisher-authority.mjs';
import {sha256} from './core.mjs';
const hex=/^[a-f0-9]{64}$/,Id=/^[a-zA-Z0-9_-]{1,100}$/;
const check=ok=>{if(!ok)throw Error('private pilot administrator input rejected');};
async function regular(path,max){const p=resolve(path),s=await lstat(p);check(s.isFile()&&!s.isSymbolicLink()&&s.size>0&&s.size<=max);const raw=await readFile(p);check(raw.length===s.size);return raw;}
async function folder(path){const p=resolve(path),s=await lstat(p);check(s.isDirectory()&&!s.isSymbolicLink());return realpath(p);}
const fields=['format','mode','pilotId','origin','stableRootPin','deliveryPin','customerRef','account','accountId','databaseId','bucketName','betaRootPin','reviewPin','ownerPin'];
export async function parsePrivatePilotConfig(input){
  check(input&&typeof input==='object'&&!Array.isArray(input)&&Object.keys(input).sort().join(',')===[...fields].sort().join(',')&&input.format===1&&input.mode==='supervised-private-pilot');
  privatePilotIdentity(input);
  const {mode,betaRootPin,reviewPin,ownerPin,...enrollment}=input;
  await renderStableEnrollmentPlan(enrollment); // validate exact account, D1 and bucket shape
  return Object.freeze({...input});
}
export async function renderPrivatePilotMigrationPlan(input){
  const v=await parsePrivatePilotConfig(input),i=privatePilotIdentity(v),marker=pilotMarker(v),
    {mode,betaRootPin,reviewPin,ownerPin,...e}=v,base=await renderStableEnrollmentPlan(e);
  return {state:'local_private_pilot_migration_plan_only',scope:'one-supervised-Stable-device-plus-one-synthetic-Beta-seat',commercial_approved:false,public_distribution:false,
    only_after_actual_enrollment_and_independent_resource_review:true,
    schema_file:'provider-private-pilot-schema.sql',schema_sha256:await sha256(await readFile(new URL('./provider-private-pilot-schema.sql',import.meta.url))),
    existing_enrollment_marker:base.marker,
    statements:[
      {sql:'INSERT INTO private_pilot_identity VALUES(1,?,?,?,?,?,?)',params:[i.pilot_id,i.beta_customer_ref,await sha256(marker),i.beta_root_pin,i.review_pin,i.owner_pin]},
      {sql:'INSERT INTO publisher_policy VALUES(1,?,?,?,?)',params:[i.review_pin,i.owner_pin,i.beta_root_pin,i.stable_root_pin]},
      {sql:"INSERT INTO customers(id,active,channel) VALUES(?,1,'beta')",params:[i.beta_customer_ref]}
    ],
    marker:{key:pilotMarkerKey(),content:marker,sha256:await sha256(marker),only_if_absent:true},
    worker:{...base.worker,main:'provider-private-pilot.mjs',vars:{...base.worker.vars,POS_GATEWAY_MODE:mode,POS_PILOT_BETA_ROOT_PIN:betaRootPin,POS_PILOT_REVIEW_PIN:reviewPin,POS_PILOT_OWNER_PIN:ownerPin}}
  };
}
// A role-plan contains only SHA-256 of a fresh secret generated on the
// supervisor workstation, never the bearer token itself. It is a reviewed
// enrollment/provisioning plan, NOT a publication or provider operation.
export async function renderPrivatePilotRolePlan(input,request,now=Math.floor(Date.now()/1000)){
  const v=await parsePrivatePilotConfig(input),i=privatePilotIdentity(v);
  check(request&&typeof request==='object'&&!Array.isArray(request)&&Object.keys(request).sort().join(',')==='actor,channel,digest,expires,role');
  const {actor,channel,digest,expires,role}=request;
  check(['beta','stable'].includes(channel)&&['support','builder','approver','publisher'].includes(role)&&typeof actor==='string'&&typeof digest==='string'&&hex.test(digest)&&Number.isSafeInteger(now)&&Number.isSafeInteger(expires)&&expires>now&&expires<=now+86400);
  if(role==='support'){
    check(/^pilot-support-[a-z0-9_-]{1,40}$/.test(actor));
    return {state:'local_scoped_role_plan_only',commercial:false,channel,statement:{sql:'INSERT INTO support_accounts(id,customer_id,credential_hash,active,expires) VALUES(?,?,?,1,?)',params:[actor,channel==='beta'?i.beta_customer_ref:i.customer_ref,digest,expires]}};
  }
  check(new RegExp('^pilot-'+channel+'-'+role+'-[a-z0-9_-]{1,40}$').test(actor));
  return {state:'local_scoped_role_plan_only',commercial:false,channel,statement:{sql:'INSERT INTO publisher_accounts(id,role,credential_hash,active,expires) VALUES(?,?,?,1,?)',params:[actor,role,digest,expires]}};
}
export function parsePrivatePilotAction(args){
  check(Array.isArray(args)&&args.length>=3);
  const [config,keys,action,...rest]=args;
  const expected={preflight:0,status:3,'status-catalog':3,draft:2,approve:3,publish:2,withdraw:2};
  check(Object.hasOwn(expected,action));
  const mutate=!['preflight','status','status-catalog'].includes(action);
  check(rest.length===expected[action]+(mutate?1:0)&&(!mutate||rest.at(-1)==='--confirm-private-pilot'));
  const [channel,...params]=rest.slice(0,expected[action]);
  check(action==='preflight'||['beta','stable'].includes(channel));
  if(['approve','publish','withdraw','status'].includes(action))check(Id.test(params[0]));
  if(action==='approve'||action==='status-catalog')check(hex.test(params[action==='approve'?1:0]));
  if(action==='status'||action==='status-catalog')check(['builder','approver','publisher'].includes(params[1]));
  return {config,keys,action,channel,params};
}
export async function runPrivatePilot(args,env=process.env,{open=cfg=>PublisherAuthority.openProviderPrivatePilot(cfg)}={}){
  const {config,keys,action,channel,params}=parsePrivatePilotAction(args),value=await parsePrivatePilotConfig(JSON.parse(await regular(config,16*1024)));
  const publicDir=await folder(keys);
  const provider={...value,token:env.POS_PRIVATE_PILOT_D1_TOKEN,accessKeyId:env.POS_PRIVATE_PILOT_R2_ACCESS_KEY,secretAccessKey:env.POS_PRIVATE_PILOT_R2_SECRET_KEY};
  check(typeof provider.token==='string'&&typeof provider.accessKeyId==='string'&&typeof provider.secretAccessKey==='string');
  const read=n=>regular(join(publicDir,n),1024*1024);
  const [reviewPem,ownerPem,betaRoot,stableRoot]=await Promise.all(['review.pem','owner.pem','beta-root.json','stable-root.json'].map(read));
  const roles={draft:'builder',approve:'approver',publish:'publisher',withdraw:'publisher'};
  const role=['status','status-catalog'].includes(action)?params[1]:roles[action];
  const token=action==='preflight'?null:env['POS_PRIVATE_PILOT_'+channel.toUpperCase()+'_'+role.toUpperCase()+'_TOKEN'];
  check(action==='preflight'||hex.test(token??''));
  // Entire local bundle validated structurally before provider calls.
  const bundle=action==='draft'?await loadPrivatePilotBundle(params[0],channel):null;
  const authority=await open({provider,reviewPem,ownerPem,betaRoot,stableRoot});
  try{
    if(action==='preflight')return {state:'private_pilot_resource_identity_confirmed',commercial:false};
    if(action==='status'||action==='status-catalog')return authority.inspect(token,role,action==='status'?'release':'catalog',params[0],channel);
    if(action==='draft'){const d=await authority.draft(token,channel,bundle);return {state:'drafted',channel,release:d.release,digest:d.digest,commercial:false};}
    await authority[action](token,...params,channel);
    return {state:{approve:'approved',publish:'published_private_pilot_only',withdraw:'withdrawn'}[action],channel,release:params[0],commercial:false};
  }finally{authority.close();}
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
  try{
    const args=process.argv.slice(2);
    if(args.length===2&&args[0]==='render-migration-plan')console.log(JSON.stringify(await renderPrivatePilotMigrationPlan(JSON.parse(await regular(args[1],16*1024))),null,2));
    else if(args.length===3&&args[0]==='render-role-plan')console.log(JSON.stringify(await renderPrivatePilotRolePlan(JSON.parse(await regular(args[1],16*1024)),JSON.parse(await regular(args[2],16*1024))),null,2));
    else console.log(JSON.stringify(await runPrivatePilot(args)));
  }catch{console.error('Private pilot operation not confirmed. Inspect exact remote state before retry. No public/commercial operation or automatic migration is supported.');process.exitCode=1;}
}
