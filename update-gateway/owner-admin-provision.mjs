// Local owner workstation only. No schema changes, no remote resource creation,
// no publisher authority, and no production support. Credentials never in argv.
import {randomBytes} from 'node:crypto';
import {readFile,lstat} from 'node:fs/promises';
import {resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {parseStagingConfig} from './provider-staging-cli.mjs';
import {ProviderStagingD1} from './provider-d1-admin.mjs';
import {ProviderStagingR2} from './provider-r2-admin.mjs';
import {SqlStore,sha256} from './core.mjs';
const idPattern=/^stg-owner-[a-z0-9][a-z0-9_-]{0,63}$/;
const hex=/^[0-9a-f]{64}$/;
const requireTrue=v=>{if(!v)throw Error('Owner administration operation not confirmed; inspect exact state before retry.');};
export function parseOwnerProvision(args){
 const [config,action,id,...rest]=args;
 requireTrue(typeof config==='string'&&idPattern.test(id)&&['status','create','rotate','disable'].includes(action));
 if(action==='status'){requireTrue(rest.length===0);return {config,action,id};}
 const expected=action==='create'?null:Number(rest.shift());
 requireTrue(expected===null||Number.isSafeInteger(expected)&&expected>0);
 requireTrue(rest.length===2&&rest[0]==='--confirm-stage'&&hex.test(rest[1]));
 return {config,action,id,expected,stageId:rest[1]};
}
export async function changeOwnerCredential(store,request,now){
 const {action,id,expected}=request;
 requireTrue(idPattern.test(id)&&Number.isSafeInteger(now)&&now>0);
 const current=await store.one('SELECT id,active,issued_at,expires,credential_hash FROM owner_admin_accounts WHERE id=?',id);
 if(action==='status')return {state:'owner_admin_status',commercial:false,account:current?{id:current.id,active:current.active,issued_at:current.issued_at,expires:current.expires}:null};
 requireTrue(action==='create'?!current:!!current&&current.issued_at===expected);
 if(action==='disable'){
  requireTrue(current.active===1);
  const r=await store.run('UPDATE owner_admin_accounts SET active=0 WHERE id=? AND issued_at=? AND active=1',id,expected);
  requireTrue(Number(r?.meta?.changes??r?.changes)===1);
  return {state:'owner_admin_disabled',commercial:false,id};
 }
 requireTrue(action==='create'||action==='rotate'&&now>expected);
 const token=randomBytes(32).toString('hex'),digest=await sha256(token),expiry=now+7200;
 const r=action==='create'
  ?await store.run('INSERT INTO owner_admin_accounts(id,credential_hash,active,issued_at,expires) VALUES(?,?,1,?,?)',id,digest,now,expiry)
  :await store.run('UPDATE owner_admin_accounts SET credential_hash=?,active=1,issued_at=?,expires=? WHERE id=? AND issued_at=?',digest,now,expiry,id,expected);
 // SQLite direct changes is 1; D1 REST meta.changes includes the AFTER
 // trigger that registers a credential's immutable history (total changes 2).
 // Never rely exclusively on the reported count: verify exact account/history.
 requireTrue([1,2].includes(Number(r?.meta?.changes??r?.changes)));
 const proof=await store.one('SELECT id FROM owner_admin_accounts WHERE id=? AND credential_hash=? AND issued_at=? AND expires=? AND active=1',id,digest,now,expiry);
 const history=await store.one('SELECT owner_id FROM owner_admin_credential_history WHERE digest=?',digest);
 requireTrue(proof?.id===id&&history?.owner_id===id);
 if(action==='rotate'){
  const priorHistory=await store.one('SELECT owner_id FROM owner_admin_credential_history WHERE digest=?',current.credential_hash);
  requireTrue(priorHistory?.owner_id===id);
 }
 return {state:'owner_admin_credential_ready',commercial:false,id,issued_at:now,expires:expiry,token};
}
export async function runOwnerProvision(args,env=process.env){
 const request=parseOwnerProvision(args),path=resolve(request.config),st=await lstat(path);
 requireTrue(st.isFile()&&!st.isSymbolicLink()&&st.size>0&&st.size<=16384);
 const cfg=parseStagingConfig(JSON.parse(await readFile(path,'utf8')));
 requireTrue(request.action==='status'||request.stageId===cfg.stageId);
 const provider={...cfg,token:env.POS_STAGING_D1_TOKEN,accessKeyId:env.POS_STAGING_R2_ACCESS_KEY,secretAccessKey:env.POS_STAGING_R2_SECRET_KEY};
 requireTrue(typeof provider.token==='string'&&typeof provider.accessKeyId==='string'&&typeof provider.secretAccessKey==='string');
 const bucket=await ProviderStagingR2.open(provider);
 try{
  const db=await ProviderStagingD1.open({...provider,bucket});
  return await changeOwnerCredential(new SqlStore(db),request,Math.floor(Date.now()/1000));
 }finally{bucket.close();}
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 try{
  if(!process.stdout.isTTY)throw Error('Use local interactive console.');
  const result=await runOwnerProvision(process.argv.slice(2));
  // The token is displayed once to the owner locally. Never paste it into chat,
  // a support report, repository, CI, log file, or a shell argument.
  console.log(JSON.stringify(result,null,2));
 }catch{console.error('Owner administration not confirmed. Inspect exact state before performing another action.');process.exitCode=1;}
}
