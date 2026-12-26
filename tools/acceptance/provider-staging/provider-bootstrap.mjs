// Local operator module, staged for review. No CLI, no automatic deploy or publish.
// Call only from a reviewed same-process synthetic staging rehearsal.
import {readFile,lstat} from 'node:fs/promises';
import {createHash,createPublicKey,randomBytes} from 'node:crypto';
import {join} from 'node:path';
import {parseStagingConfig,renderStagingIdentityPlan,renderStagingWorkerConfig} from '../../../update-gateway/provider-staging-cli.mjs';
import {createRequire} from 'node:module';
const {S3Client,ListObjectsV2Command,PutObjectCommand,HeadObjectCommand,GetObjectCommand}=createRequire(new URL('../../../update-gateway/package.json',import.meta.url))('@aws-sdk/client-s3');
const sha=b=>createHash('sha256').update(b).digest('hex');
const check=(v,m='bootstrap precondition rejected')=>{if(!v)throw Error(m);};
const schemaPins=Object.freeze({'schema.sql':'d3168477791da319cbd6eb6eb103918d412efbaaa116797de9968978c686a68d','provider-staging-schema.sql':'6d848b6fbe8865ab636e1f3962cc4898d0861c412501ee30d07fc89ac6094b1a'});
const hex=/^[a-f0-9]{64}$/;
const roles=['builder','approver','publisher','support'];
const customer='stg-customer-test-1';
const noProviderObjects="SELECT type,name FROM sqlite_master WHERE substr(name,1,7)<>'sqlite_' AND substr(name,1,4)<>'_cf_' ORDER BY type,name";
const safeRead=async(path,max=1024*1024)=>{const s=await lstat(path);check(s.isFile()&&!s.isSymbolicLink()&&s.size>0&&s.size<=max);const b=await readFile(path);check(b.length===s.size);return b;};
const readJson=async(path)=>JSON.parse(await safeRead(path));
function split(text){
  let current='',trigger=false;const out=[];
  for(const raw of text.split(/\r?\n/)){const line=raw.trim();if(!line||line.startsWith('--')){if(current)current+='\n'+raw;continue;}
    if(!current){trigger=/^CREATE TRIGGER\b/i.test(line);check(/^CREATE (?:TRIGGER|TABLE|INDEX)\b|^PRAGMA foreign_keys = ON;$/i.test(line));}
    current+=(current?'\n':'')+raw;
    if(trigger?/\bEND;\s*$/i.test(line):/;\s*$/.test(line)){if(current.trim()!=='PRAGMA foreign_keys = ON;')out.push({sql:current,params:[]});current='';trigger=false;}
  }
  check(!current);return out;
}
export async function pinnedDDL(schemaDir){
  const statements=[];
  for(const [name,pin] of Object.entries(schemaPins)){const b=await safeRead(join(schemaDir,name));check(sha(b)===pin,'schema source mismatch');statements.push(...split(b.toString('utf8')));}
  check(statements.length===70);return statements;
}
function pemPin(b){
  const t=b.toString('utf8');check(t.startsWith('-----BEGIN PUBLIC KEY-----')&&t.length<=8192);
  const k=createPublicKey(t),p=k.export({type:'spki',format:'pem'});check(k.asymmetricKeyType==='rsa'&&[3072,4096].includes(k.asymmetricKeyDetails?.modulusLength)&&t.replace(/\r\n?/g,'\n').trim()===p.trim());return sha(p);
}
function payload(raw){const e=JSON.parse(raw);check(typeof e.payload==='string'&&Array.isArray(e.signatures));return JSON.parse(Buffer.from(e.payload,'base64'));}
export async function preparePlan(resource,kit,schemaDir,now){
  check(Number.isSafeInteger(now)&&now>0);
  const names=Object.keys(resource).sort().join(',');check(names==='accountId,bucketName,databaseId,databaseName,stageId,workersDevAccount');
  check(hex.test(resource.stageId)&&resource.bucketName==='pos-staging-'+resource.stageId.slice(0,16)&&resource.databaseName===resource.bucketName);
  const report=await readJson(join(kit,'TEST-ONLY.json')),pins=await readJson(join(kit,'pins.json')),keys=join(kit,'public-keys');
  check(report.format===1&&report.state==='synthetic_provider_staging_kit'&&report.commercial===false&&report.field_acceptance===false&&report.resource_created===false&&report.fixture_customer===customer&&Number.isSafeInteger(report.expires_at)&&report.expires_at>now+600);
  // The exact previously generated local fixture must still be fresh. Public pins are independently recomputed.
  const [review,owner,beta,stable]=await Promise.all(['review.pem','owner.pem','beta-root.json','stable-root.json'].map(n=>safeRead(join(keys,n))));
  check(pemPin(review)===pins.review_pin&&pemPin(owner)===pins.owner_pin&&sha(beta)===pins.beta_root_pin&&sha(stable)===pins.stable_root_pin);
  const br=payload(beta),sr=payload(stable);
  check(br.kind==='root'&&br.domain==='beta'&&sr.kind==='root'&&sr.domain==='stable'&&br.expires_at>=report.expires_at&&sr.expires_at>=report.expires_at);
  const cfg=parseStagingConfig({format:1,mode:'provider-staging',accountId:resource.accountId,databaseId:resource.databaseId,bucketName:resource.bucketName,
    stageId:resource.stageId,origin:`https://${resource.bucketName}.${resource.workersDevAccount}.workers.dev`,betaRootPin:pins.beta_root_pin,routeMode:'workers-dev-staging',workersDevAccount:resource.workersDevAccount});
  const identity=await renderStagingIdentityPlan(cfg,pins),ddl=await pinnedDDL(schemaDir);
  return {cfg,identity,ddl,expires:report.expires_at,worker:renderStagingWorkerConfig(cfg)};
}
async function boundedJson(r){check(r.ok&&/^application\/json(?:;|$)/i.test(r.headers.get('content-type')||'')&&r.body);const reader=r.body.getReader();let n=0;const parts=[];try{for(;;){const x=await reader.read();if(x.done)break;n+=x.value.length;check(n<=2*1024*1024);parts.push(Buffer.from(x.value));}}finally{await reader.cancel().catch(()=>{});reader.releaseLock();}const d=JSON.parse(Buffer.concat(parts).toString('utf8'));check(d.success===true&&Array.isArray(d.errors)&&d.errors.length===0);return d.result;}
export async function bootstrap(resource,kit,schemaDir,env,confirm,{fetchImpl=fetch,clientFactory=c=>new S3Client(c),now=()=>Math.floor(Date.now()/1000),consume}={}){
  // No secrets or mutable content from CLI, no credential discovery. Caller must consume ephemeral secrets in memory;
  // no JSON command output, files, shell arguments or logs contain these credentials.
  check(confirm==='--confirm-initialize-empty-synthetic-stage'&&typeof consume==='function');
  const plan=await preparePlan(resource,kit,schemaDir,now());
  const token=env.POS_STAGING_D1_TOKEN,accessKeyId=env.POS_STAGING_R2_ACCESS_KEY,secretAccessKey=env.POS_STAGING_R2_SECRET_KEY;
  check(typeof token==='string'&&/^[A-Za-z0-9_-]{20,256}$/.test(token)&&typeof accessKeyId==='string'&&/^[A-Za-z0-9_-]{16,256}$/.test(accessKeyId)&&typeof secretAccessKey==='string'&&/^[A-Za-z0-9_-]{16,256}$/.test(secretAccessKey));
  const c=plan.cfg,base=`https://api.cloudflare.com/client/v4/accounts/${c.accountId}/d1/database/${c.databaseId}`;
  const call=async(path,batch)=>boundedJson(await fetchImpl(base+path,{method:batch?'POST':'GET',redirect:'error',headers:{Authorization:'Bearer '+token,'Content-Type':'application/json',Accept:'application/json'},...(batch?{body:JSON.stringify({batch})}:{}),signal:AbortSignal.timeout(30000)}));
  const query=async(batch)=>{check(batch.length>0&&batch.length<=100);const r=await call('/query',batch);check(Array.isArray(r)&&r.length===batch.length&&r.every(x=>x.success===true&&x.meta?.served_by_primary===true&&Number.isSafeInteger(x.meta.changes)&&x.meta.changes>=0&&Array.isArray(x.results)));return r;};
  const client=clientFactory({endpoint:`https://${c.accountId}.r2.cloudflarestorage.com`,region:'auto',forcePathStyle:true,followRegionRedirects:false,maxAttempts:1,credentials:{accessKeyId,secretAccessKey},requestChecksumCalculation:'WHEN_REQUIRED',responseChecksumValidation:'WHEN_REQUIRED'});
  const send=(Cmd,input)=>client.send(new Cmd({Bucket:c.bucketName,...input}),{abortSignal:AbortSignal.timeout(30000)});
  const s=(sql,params=[])=>({sql,params});
  const emptyBucket=async()=>{const r=await send(ListObjectsV2Command,{MaxKeys:1});check(r.IsTruncated===false&&(!r.Contents||r.Contents.length===0)&&(!r.CommonPrefixes||r.CommonPrefixes.length===0),'R2 not empty');};
  const secrets=Object.create(null);let phase='preflight';
  try{
    const meta=await call('');check(meta.uuid===c.databaseId&&meta.name===resource.databaseName);
    const [inv]=await query([s(noProviderObjects)]);check(inv.meta.changes===0&&inv.results.length===0,'D1 not empty');await emptyBucket();
    check(plan.expires>now()+600,'kit nearly expired');
    for(const role of roles)secrets[role]=randomBytes(32).toString('hex');
    check(new Set(Object.values(secrets)).size===4);
    const all=[...plan.ddl,...plan.identity.identity_batch,s('INSERT INTO customers VALUES(?,1,?)',[customer,'beta']),
      ...roles.slice(0,3).map(role=>s('INSERT INTO publisher_accounts VALUES(?,?,?,1,?)',['stg-'+role,role,sha(secrets[role]),plan.expires])),
      s('INSERT INTO support_accounts VALUES(?,?,?,1,?)',['stg-support',customer,sha(secrets.support),plan.expires])];
    phase='d1_commit_uncertain';await query(all);
    phase='d1_initialized_marker_pending';
    const [i,p,a,b,d]=await query([s('SELECT * FROM provider_staging_identity WHERE id=1'),s('SELECT * FROM publisher_policy WHERE id=1'),
      s('SELECT id,role,active,expires FROM publisher_accounts ORDER BY role'),s('SELECT id,customer_id,active,expires FROM support_accounts'),s('SELECT id,active,channel FROM customers')]);
    const im=i.results[0],pm=p.results[0],pv=plan.identity.identity_batch[0].params;
    check(i.results.length===1&&im.stage_id===c.stageId&&im.origin===c.origin&&im.marker_sha===plan.identity.marker.sha256&&im.beta_root_pin===c.betaRootPin);
    check(p.results.length===1&&[pm.review_pin,pm.owner_pin,pm.beta_root_pin,pm.stable_root_pin].join(',')===pv.join(','));
    check(a.results.length===3&&a.results.every((x,j)=>x.id==='stg-'+roles.slice(0,3).sort()[j]&&x.role===roles.slice(0,3).sort()[j]&&x.active===1&&x.expires===plan.expires));
    check(b.results.length===1&&b.results[0].id==='stg-support'&&b.results[0].customer_id===customer&&b.results[0].active===1&&b.results[0].expires===plan.expires&&d.results.length===1&&d.results[0].id===customer&&d.results[0].channel==='beta'&&d.results[0].active===1);
    await emptyBucket();
    const marker=Buffer.from(plan.identity.marker.content),Key=plan.identity.marker.key,checksum=Buffer.from(plan.identity.marker.sha256,'hex').toString('base64');
    phase='r2_marker_uncertain';const put=await send(PutObjectCommand,{Key,Body:marker,ContentLength:marker.length,IfNoneMatch:'*',ChecksumAlgorithm:'SHA256',ChecksumSHA256:checksum,ContentType:'application/json'});check(put.$metadata?.httpStatusCode===200);
    const head=await send(HeadObjectCommand,{Key,ChecksumMode:'ENABLED'});check(head.ContentLength===marker.length&&head.ChecksumSHA256===checksum);
    const get=await send(GetObjectCommand,{Key,ChecksumMode:'ENABLED'});check(get.ContentLength===marker.length&&get.ChecksumSHA256===checksum&&get.Body?.[Symbol.asyncIterator]);
    let n=0;const chunks=[];for await(const chunk of get.Body){n+=chunk.length;check(n<=marker.length);chunks.push(Buffer.from(chunk));}check(n===marker.length&&Buffer.concat(chunks).equals(marker));
    phase='initialized_verified';const report={state:phase,commercial:false,stageId:c.stageId,ddlStatements:plan.ddl.length,roles:4,expires:plan.expires,workerDeployed:false,published:false};
    await consume({report,worker:plan.worker,config:c,roleTokens:secrets});
    return report;
  }catch{throw Error('Synthetic staging bootstrap NOT completed: '+phase+'. Inspect exact state; do not retry, overwrite or clean automatically.');}
  finally{for(const role of roles)delete secrets[role];client.destroy?.();}
}
