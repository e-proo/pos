// One operator session for a fresh, private synthetic Beta stage. No production
// operation, provider credential discovery, or automatic Worker deployment.
import {readFile,lstat,mkdir,writeFile} from 'node:fs/promises';
import {resolve,join} from 'node:path';
import {fileURLToPath,pathToFileURL} from 'node:url';
import {createInterface} from 'node:readline/promises';
import {createHash} from 'node:crypto';
import {prepareSyntheticStagingKit} from '../pos-provider-staging-kit.mjs';
import {bootstrap} from './provider-bootstrap.mjs';
import {runStaging} from '../../../update-gateway/provider-staging-cli.mjs';
import {runStagingNetworkSmoke} from '../../../update-gateway/provider-staging-smoke.mjs';
import {PublisherAuthority} from '../../../update-gateway/publisher-authority.mjs';
const check=(value,message='staging session guard rejected')=>{if(!value)throw Error(message);};
const hex=/^[a-f0-9]{64}$/;
const sha=b=>createHash('sha256').update(b).digest('hex');
const safeRead=async(path,max=16384)=>{
  const st=await lstat(path);check(st.isFile()&&!st.isSymbolicLink()&&st.size>0&&st.size<=max);
  const b=await readFile(path);check(b.length===st.size);return b;
};
const json=async(path)=>JSON.parse(await safeRead(path));
const creds=['POS_STAGING_D1_TOKEN','POS_STAGING_R2_ACCESS_KEY','POS_STAGING_R2_SECRET_KEY'];
const nowSeconds=()=>Math.floor(Date.now()/1000);
export function validateResource(value){
  check(value&&Object.keys(value).sort().join(',')==='accountId,bucketName,databaseId,databaseName,stageId,workersDevAccount');
  check(typeof value.stageId==='string'&&hex.test(value.stageId)&&/^[a-f0-9]{32}$/.test(value.accountId)&&
    /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/.test(value.databaseId)&&
    value.databaseName==='pos-staging-'+value.stageId.slice(0,16)&&value.bucketName===value.databaseName&&
    /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(value.workersDevAccount),'unexpected dedicated staging target');
  return Object.freeze({...value});
}
async function verifyReviewedKit(kit,report,now){
  check(report?.commercial===false&&report.state==='synthetic_provider_staging_kit'&&report.fixture_customer==='stg-customer-test-1'&&report.archive_bytes>=2&&report.archive_bytes<=1024*1024&&hex.test(report.archive_sha256)&&report.expires_at>now()+600,'invalid or expiring synthetic kit');
  const ident=await json(join(kit,'archive-identity.json'));
  const file=await safeRead(join(kit,'reviewed-bundle','p0','release.zip'),1024*1024);
  check(ident.sha256===report.archive_sha256&&ident.bytes===report.archive_bytes&&file.length===ident.bytes&&sha(file)===ident.sha256,'independent local archive identity differs');
  return ident;
}
export async function runProviderSession({resource,workdir,schemaDir,env,confirm,waitForDeployment,emit,php=env.POS_TEST_PHP||'php'},
  {prepare=prepareSyntheticStagingKit,initialize=bootstrap,action=runStaging,smoke=runStagingNetworkSmoke,now=nowSeconds,verifyKit=verifyReviewedKit}={}){
  const target=validateResource(resource),stage=target.stageId,bucket=target.bucketName;
  const origin='https://'+bucket+'.'+target.workersDevAccount+'.workers.dev';
  check(confirm==='--confirm-isolated-synthetic-session'&&typeof waitForDeployment==='function'&&typeof emit==='function');
  const providerEnv=Object.create(null);
  for(const name of creds){check(typeof env[name]==='string'&&/^[A-Za-z0-9_-]{16,256}$/.test(env[name]),'invalid dedicated provider credential');providerEnv[name]=env[name];}
  const out=resolve(workdir);
  const parent=await lstat(resolve(out,'..'));check(parent.isDirectory()&&!parent.isSymbolicLink(),'session output parent invalid');
  await mkdir(out,{mode:0o700}); // never overwrite or reuse prior state
  let phase='local_kit',result;
  try{
    const kit=join(out,'synthetic-kit'),report=await prepare(kit,'--confirm-synthetic-staging',{php,now});
    const identity=await verifyKit(kit,report,now);
    phase='bootstrap';
    await initialize(target,kit,schemaDir,providerEnv,'--confirm-initialize-empty-synthetic-stage',{
      now,
      consume:async({report:boot,worker,config,roleTokens})=>{
        check(boot.state==='initialized_verified'&&boot.commercial===false&&boot.stageId===stage&&config.origin===origin&&hex.test(config.betaRootPin)&&worker.name===bucket&&worker.workers_dev===true&&worker.preview_urls===false,'unexpected initialized stage');
        // Only public identity/configuration is persisted. Role token values never leave this process.
        const cfg=join(out,'staging-config.json'),keys=join(kit,'public-keys'),bundle=join(kit,'reviewed-bundle');
        await writeFile(cfg,JSON.stringify(config,null,2)+'\n',{flag:'wx',mode:0o600});
        await writeFile(join(out,'staging-worker.json'),JSON.stringify(worker,null,2)+'\n',{flag:'wx',mode:0o600});
        phase='await_worker';
        emit({state:'initialized_verified_waiting_worker',commercial:false,stageId:stage,origin,betaRootPin:config.betaRootPin,expires_at:boot.expires,ddlStatements:boot.ddlStatements,roles:boot.roles});
        check(await waitForDeployment({origin,expires:boot.expires})===true,'operator did not confirm staging Worker');
        check(now()+120<boot.expires,'synthetic kit expired or nearly expired');
        const roleEnv={...providerEnv,POS_STAGING_BUILDER_TOKEN:roleTokens.builder,POS_STAGING_APPROVER_TOKEN:roleTokens.approver,POS_STAGING_PUBLISHER_TOKEN:roleTokens.publisher};
        const invoke=(...args)=>action([cfg,keys,...args],roleEnv,{open:v=>PublisherAuthority.openProviderStaging({...v,php})});
        const preflight=()=>invoke('preflight');
        let release=null,digest=null;
        try{
          phase='authority_preflight';
          const verified=await preflight();check(verified.state==='staging_resource_identity_confirmed'&&verified.commercial===false);
          phase='draft';
          const d=await invoke('draft',bundle,'--confirm-staging');
          check(d.state==='drafted'&&hex.test(d.release)&&hex.test(d.digest)&&d.commercial===false);
          release=d.release;digest=d.digest;
          phase='approve';
          const pre=await invoke('status',release,'approver');
          check(pre.state==='draft'&&pre.digest===digest&&pre.commercial===false&&!pre.expired);
          const a=await invoke('approve',release,digest,'--confirm-staging');
          check(a.state==='approved'&&a.release===release&&a.commercial===false);
          phase='publish';
          const approved=await invoke('status',release,'publisher');
          check(approved.state==='approved'&&approved.digest===digest&&!approved.expired&&approved.commercial===false);
          const p=await invoke('publish',release,'--confirm-staging');
          check(p.state==='published_staging_only'&&p.release===release&&p.commercial===false);
          const published=await invoke('status',release,'publisher');
          check(published.state==='published'&&published.current_head===true&&published.digest===digest&&published.commercial===false);
          phase='https_smoke';
          let outcome;
          try {
            outcome=await smoke({config,customer:'stg-customer-test-1',release,name:'p0.zip',expectedSha:identity.sha256,expectedBytes:identity.bytes,supportToken:roleTokens.support,preflight,confirm:true});
            check(outcome.commercial===false&&outcome.range_resume_verified===true&&outcome.device_revoked===true&&outcome.revoked_grant_denied===true&&outcome.archive_sha256===identity.sha256&&outcome.archive_bytes===identity.bytes,'actual network acceptance not confirmed');
          } finally {
            // Withdraw only this exact published synthetic record after independently
            // rechecking it; never delete blobs or retry an uncertain mutation.
            phase='withdraw';
            const exact=await invoke('status',release,'publisher');
            check(exact.state==='published'&&exact.current_head===true&&exact.digest===digest&&exact.commercial===false,'cannot confirm exact release for withdrawal');
            const w=await invoke('withdraw',release,'--confirm-staging');
            check(w.state==='withdrawn'&&w.release===release&&w.commercial===false);
            const final=await invoke('status',release,'publisher');
            check(final.state==='withdrawn'&&final.current_head===false&&final.digest===digest&&final.commercial===false);
          }
          phase='complete';
          result={state:'synthetic_provider_session_pass',commercial:false,stageId:stage,origin,release,archive_sha256:outcome.archive_sha256,archive_bytes:outcome.archive_bytes,device_revoked:true,range_resume_verified:true,revoked_grant_denied:true,release_withdrawn:true};
          emit(result);
        }finally{
          for(const n of Object.keys(roleEnv))delete roleEnv[n];
        }
      }
    });
    check(result&&phase==='complete','staging session has no confirmed result');return result;
  }catch{
    // Never echo exception content, provider payload, local credentials or stack.
    // A partially initialized stage is NOT reusable by blind re-execution.
    throw Error('Staging session not confirmed at '+phase+'. Do not rerun or delete resources; inspect exact state first.');
  }finally{
    for(const n of creds)delete providerEnv[n];
  }
}
async function main(args){
  check(args.length===3&&args[2]==='--confirm-isolated-synthetic-session');
  const resource=validateResource(await json(resolve(args[0])));
  const io=createInterface({input:process.stdin,output:process.stdout,terminal:process.stdin.isTTY});
  // Do not forward provider keys to the PHP fixture or verifier subprocesses.
  const env={POS_TEST_PHP:process.env.POS_TEST_PHP};
  for(const name of creds){env[name]=process.env[name];delete process.env[name];}
  try{
    await runProviderSession({resource,workdir:args[1],schemaDir:fileURLToPath(new URL('../../../update-gateway/',import.meta.url)),env,confirm:args[2],
      emit:value=>console.log(JSON.stringify(value,null,2)),
      waitForDeployment:async({expires})=>{
        console.log('WAIT: share the public initialized status only, not credentials. Do not type DEPLOYED until the maintainer confirms the exact Worker.');
        console.log('Fixture expires at '+new Date(expires*1000).toISOString());
        return (await io.question('Type DEPLOYED to continue (or STOP): ')).trim()==='DEPLOYED';
      }});
  }finally{for(const name of creds)delete env[name];io.close();}
}
if(process.argv[1]&&import.meta.url===pathToFileURL(resolve(process.argv[1])).href){
  try{await main(process.argv.slice(2));}catch(e){
    // Only explicitly constructed safe failure phase messages are output.
    console.error(/^Staging session not confirmed at [a-z_]+\./.test(e.message)?e.message:'Synthetic staging session rejected before initialization.');
    process.exitCode=1;
  }
}
