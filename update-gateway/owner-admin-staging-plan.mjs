// Read-only owner-admin rollout plan for an existing, independently verified
// provider staging binding. Never runs remote DDL, deploys or signs releases.
import {readFile,lstat} from 'node:fs/promises';
import {resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {DatabaseSync} from 'node:sqlite';
import {sha256,SqlStore} from './core.mjs';
import {parseStagingConfig,renderStagingWorkerConfig} from './provider-staging-cli.mjs';

const schemaQuery="SELECT type,name,sql FROM sqlite_master WHERE name LIKE 'owner_%' AND type IN ('table','trigger','index','view') ORDER BY type,name";
const normalize=sql=>typeof sql==='string'?sql.trim().replace(/;$/,'').replace(/\s+/g,' '):'';
const projection=rows=>rows.map(({type,name,sql})=>({type,name,sql:normalize(sql)}));
const digest=async rows=>sha256(JSON.stringify(projection(rows)));
const reject=()=>{throw Error('Owner administration rollout plan not confirmed. No remote mutation attempted.');};
async function localSql(name){return readFile(new URL(name,import.meta.url),'utf8');}
export async function expectedOwnerSchema(){
 const db=new DatabaseSync(':memory:');
 try{
  for(const name of ['./schema.sql','./provider-staging-schema.sql','./owner-admin-schema.sql'])db.exec(await localSql(name));
  return db.prepare(schemaQuery).all();
 }finally{db.close();}
}
export async function inspectOwnerAdminPlan(store,value){
 const cfg=parseStagingConfig(value),expected=await expectedOwnerSchema();
 const identity=await store.one('SELECT stage_id,origin,beta_root_pin FROM provider_staging_identity WHERE id=1');
 if(!identity||identity.stage_id!==cfg.stageId||identity.origin!==cfg.origin||identity.beta_root_pin!==cfg.betaRootPin)reject();
 const actual=await store.all(schemaQuery);
 const expectedHash=await digest(expected),actualHash=await digest(actual);
 const schemaState=actual.length===0?'absent':actual.length===expected.length&&actualHash===expectedHash?'exact':'partial_or_drifted';
 // Projection contains only safe release identifiers and aggregate counts,
 // never customer credentials, hashes, device tokens or accounting data.
 const counts=await store.one(`SELECT (SELECT count(*) FROM customers) AS customers,
  (SELECT count(*) FROM devices) AS devices,(SELECT count(*) FROM devices WHERE active=1) AS devices_active_flag,
  (SELECT count(*) FROM releases) AS releases,
  (SELECT count(*) FROM channel_heads) AS heads`);
 const heads=await store.all('SELECT channel,visibility,release_id,version FROM channel_heads ORDER BY channel,visibility');
 if(!counts||Object.values(counts).some(x=>!Number.isSafeInteger(x)||x<0)||counts.heads!==heads.length)reject();
 const clean=renderStagingWorkerConfig(cfg);
 // These flags are proposed only when the exact optional schema exists.
 // The returned config has no credentials and never deploys a Worker.
 const proposed=schemaState==='exact'?{...clean,vars:{...clean.vars,POS_STAGING_ADMIN_UI:'enabled',POS_STAGING_OWNER_UI:'enabled'}}:null;
 return {
  state:'owner_admin_staging_readonly_plan',commercial:false,stage_id:cfg.stageId,
  schema:{state:schemaState,expected_objects:expected.length,observed_objects:actual.length,expected_sha256:expectedHash,observed_sha256:actualHash,migration_file_sha256:await sha256(await localSql('./owner-admin-schema.sql'))},
  transport_snapshot:{...counts,heads:heads.map(({channel,visibility,release_id,version})=>({channel,visibility,release_id,version}))},
  next_action:schemaState==='exact'?'review_existing_stage_worker_config':'absent'===schemaState?'owner_review_schema_backup_and_separate_migration':'stop_reconcile_schema_no_retry',
  proposed_worker_config:proposed,remote_mutation:false,requires_owner_deployment_approval:true
 };
}
export async function runOwnerAdminPlan(args,env=process.env){
 if(args.length!==1)reject();
 const file=resolve(args[0]),s=await lstat(file);
 if(!s.isFile()||s.isSymbolicLink()||s.size<1||s.size>16384)reject();
 const cfg=parseStagingConfig(JSON.parse(await readFile(file,'utf8')));
 const provider={...cfg,token:env.POS_STAGING_D1_TOKEN,accessKeyId:env.POS_STAGING_R2_ACCESS_KEY,secretAccessKey:env.POS_STAGING_R2_SECRET_KEY};
 if(![provider.token,provider.accessKeyId,provider.secretAccessKey].every(x=>typeof x==='string'))reject();
 const [{ProviderStagingR2},{ProviderStagingD1}]=await Promise.all([import('./provider-r2-admin.mjs'),import('./provider-d1-admin.mjs')]);
 const bucket=await ProviderStagingR2.open(provider);
 try{
  // Both adapters independently verify the pinned, dedicated binding marker.
  const db=await ProviderStagingD1.open({...provider,bucket});
  return await inspectOwnerAdminPlan(new SqlStore(db),cfg);
 }finally{bucket.close();}
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 try{console.log(JSON.stringify(await runOwnerAdminPlan(process.argv.slice(2)),null,2));}
 catch{console.error('Read-only staging plan not confirmed. Recheck exact binding and local credentials; no migration/deployment was attempted.');process.exitCode=1;}
}
