// Local operator only. No automatic resource creation, deployment or publication.
// Actual owner approval is verified before any provider request. Use independent
// least-scoped D1 and bucket-only R2 tokens, never a client or publisher token.
import {readFile,lstat} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {fileURLToPath} from 'node:url';
import {join} from 'node:path';
import {S3Client,ListObjectsV2Command,PutObjectCommand,HeadObjectCommand,GetObjectCommand} from '@aws-sdk/client-s3';
import {renderStableEnrollmentPlan} from './provider-stable-enrollment-plan.mjs';
const sha=b=>createHash('sha256').update(b).digest('hex');
const check=(v,m='precondition rejected')=>{if(!v)throw Error(m);};
const hex=/^[a-f0-9]{64}$/;
const pins=Object.freeze({'schema.sql':'d3168477791da319cbd6eb6eb103918d412efbaaa116797de9968978c686a68d','provider-stable-enrollment-schema.sql':'ee1ea2eb51a885e8bfb71e580b59d5dd0d1d5e541ad193b172da296b7fa0634f'});
const safeRead=async(path,max=1024*1024)=>{const s=await lstat(path);check(s.isFile()&&!s.isSymbolicLink()&&s.size>0&&s.size<=max);const b=await readFile(path);check(b.length===s.size);return b;};
const sql=(sql,params=[])=>({sql,params});
const inventory="SELECT type,name FROM sqlite_master WHERE substr(name,1,7)<>'sqlite_' AND substr(name,1,4)<>'_cf_' ORDER BY type,name";
function split(text){
 let current='',trigger=false;const out=[];
 for(const raw of text.split(/\r?\n/)){const line=raw.trim();if(!line||line.startsWith('--')){if(current)current+='\n'+raw;continue;}
  if(!current){trigger=/^CREATE TRIGGER\b/i.test(line);check(/^CREATE (?:TRIGGER|TABLE|INDEX)\b|^PRAGMA foreign_keys = ON;$/i.test(line));}
  current+=(current?'\n':'')+raw;
  if(trigger?/\bEND;\s*$/i.test(line):/;\s*$/.test(line)){if(current.trim()!=='PRAGMA foreign_keys = ON;')out.push(sql(current));current='';trigger=false;}
 }check(!current);return out;
}
export async function enrollmentDDL(dir){
 const ddl=[];
 for(const [name,pin] of Object.entries(pins)){const b=await safeRead(join(dir,name));check(sha(b)===pin,'schema source mismatch');ddl.push(...split(b.toString('utf8')));}
 check(ddl.length>50&&ddl.length<98);return ddl;
}
const exe=promisify(execFile);
export async function verifyDelivery(config,{root,record,reviewer,owner,reviewPin,ownerPin,php,verifier}){
 check(hex.test(reviewPin)&&hex.test(ownerPin)&&reviewPin!==ownerPin);
 check(sha(await safeRead(root))===config.stableRootPin&&sha(await safeRead(record))===config.deliveryPin);
 const proof=JSON.parse((await exe(php,[verifier,'verify',record,reviewer,owner,reviewPin,ownerPin],{timeout:120000,maxBuffer:1048576})).stdout);
 check(proof.state==='one_supervised_customer_delivery_record_verified'&&proof.record_sha256===config.deliveryPin&&proof.customer_device_ref===config.customerRef&&proof.approved_for_one_supervised_install===true&&proof.publication_authorized===false&&proof.commercial_approved===false,'delivery scope mismatch');
 return proof;
}
async function boundedJson(r){
 check(r.ok&&/^application\/json(?:;|$)/i.test(r.headers.get('content-type')||'')&&r.body);const reader=r.body.getReader();let n=0;const parts=[];
 try{for(;;){const x=await reader.read();if(x.done)break;n+=x.value.length;check(n<=2*1024*1024);parts.push(Buffer.from(x.value));}}finally{await reader.cancel().catch(()=>{});reader.releaseLock();}
 const d=JSON.parse(Buffer.concat(parts).toString('utf8'));check(d.success===true&&Array.isArray(d.errors)&&d.errors.length===0);return d.result;
}
export async function bootstrapStableEnrollment(config,files,schemaDir,env,confirm,{fetchImpl=fetch,clientFactory=c=>new S3Client(c),now=()=>Math.floor(Date.now()/1000),verify=verifyDelivery}={}){
 check(confirm==='--confirm-initialize-empty-stable-enrollment');
 const plan=await renderStableEnrollmentPlan(config),proof=await verify(config,files),ddl=await enrollmentDDL(schemaDir),t=now();
 check(Number.isSafeInteger(proof.expires_at)&&proof.expires_at>t+600&&proof.record_sha256===config.deliveryPin&&proof.customer_device_ref===config.customerRef&&proof.approved_for_one_supervised_install===true&&proof.publication_authorized===false);
 const expiry=Math.min(t+7200,proof.expires_at);
 const token=env.POS_STABLE_D1_TOKEN,accessKeyId=env.POS_STABLE_R2_ACCESS_KEY,secretAccessKey=env.POS_STABLE_R2_SECRET_KEY,supportToken=env.POS_STABLE_SUPPORT_TOKEN;
 check(typeof token==='string'&&/^[A-Za-z0-9_-]{20,256}$/.test(token)&&typeof accessKeyId==='string'&&/^[A-Za-z0-9_-]{16,256}$/.test(accessKeyId)&&typeof secretAccessKey==='string'&&/^[A-Za-z0-9_-]{16,256}$/.test(secretAccessKey)&&typeof supportToken==='string'&&hex.test(supportToken)&&new Set([token,accessKeyId,secretAccessKey,supportToken]).size===4);
 const base='https://api.cloudflare.com/client/v4/accounts/'+config.accountId+'/d1/database/'+config.databaseId;
 const call=async(path,batch)=>boundedJson(await fetchImpl(base+path,{method:batch?'POST':'GET',redirect:'error',headers:{Authorization:'Bearer '+token,'Content-Type':'application/json',Accept:'application/json'},...(batch?{body:JSON.stringify({batch})}:{}),signal:AbortSignal.timeout(30000)}));
 const query=async(batch)=>{check(batch.length>0&&batch.length<=100);const r=await call('/query',batch);check(Array.isArray(r)&&r.length===batch.length&&r.every(x=>x.success===true&&x.meta?.served_by_primary===true&&Number.isSafeInteger(x.meta.changes)&&x.meta.changes>=0&&Array.isArray(x.results)));return r;};
 const client=clientFactory({endpoint:'https://'+config.accountId+'.r2.cloudflarestorage.com',region:'auto',forcePathStyle:true,followRegionRedirects:false,maxAttempts:1,credentials:{accessKeyId,secretAccessKey},requestChecksumCalculation:'WHEN_REQUIRED',responseChecksumValidation:'WHEN_REQUIRED'});
 const send=(Cmd,input)=>client.send(new Cmd({Bucket:config.bucketName,...input}),{abortSignal:AbortSignal.timeout(30000)});
 const emptyR2=async()=>{const r=await send(ListObjectsV2Command,{MaxKeys:1});check(r.IsTruncated===false&&(!r.Contents||r.Contents.length===0)&&(!r.CommonPrefixes||r.CommonPrefixes.length===0),'R2 not empty');};
 let phase='preflight';
 const supportId='pilot-support-'+config.pilotId.slice(0,16),digest=sha(supportToken);
 try{
  const meta=await call('');check(meta.uuid===config.databaseId&&meta.name===config.bucketName);
  const [inv]=await query([sql(inventory)]);check(inv.meta.changes===0&&inv.results.length===0,'D1 not empty');await emptyR2();
  check(expiry>now()+600,'supervised approval or role expires too soon');
  phase='d1_commit_uncertain';await query([...ddl,...plan.statements,sql('INSERT INTO support_accounts VALUES(?,?,?,1,?)',[supportId,config.customerRef,digest,expiry])]);
  phase='d1_initialized_marker_pending';
  const [i,c,a]=await query([sql('SELECT * FROM stable_enrollment_identity WHERE id=1'),sql('SELECT id,active,channel FROM customers'),sql('SELECT id,customer_id,credential_hash,active,expires FROM support_accounts')]);
  const v=i.results[0],customer=c.results[0],support=a.results[0];
  check(i.results.length===1&&v.pilot_id===config.pilotId&&v.origin===config.origin&&v.marker_sha===plan.marker.sha256&&v.stable_root_pin===config.stableRootPin&&v.delivery_pin===config.deliveryPin&&v.customer_ref===config.customerRef);
  check(c.results.length===1&&customer.id===config.customerRef&&customer.channel==='stable'&&customer.active===1);
  check(a.results.length===1&&support.id===supportId&&support.customer_id===config.customerRef&&support.credential_hash===digest&&support.active===1&&support.expires===expiry);
  await emptyR2();const marker=Buffer.from(plan.marker.content),Key=plan.marker.key,checksum=Buffer.from(plan.marker.sha256,'hex').toString('base64');
  phase='r2_marker_uncertain';
  const put=await send(PutObjectCommand,{Key,Body:marker,ContentLength:marker.length,IfNoneMatch:'*',ChecksumAlgorithm:'SHA256',ChecksumSHA256:checksum,ContentType:'application/json'});check(put.$metadata?.httpStatusCode===200);
  const head=await send(HeadObjectCommand,{Key,ChecksumMode:'ENABLED'});check(head.ContentLength===marker.length&&head.ChecksumSHA256===checksum);
  const get=await send(GetObjectCommand,{Key,ChecksumMode:'ENABLED'});check(get.ContentLength===marker.length&&get.ChecksumSHA256===checksum&&get.Body?.[Symbol.asyncIterator]);
  let n=0;const chunks=[];for await(const chunk of get.Body){n+=chunk.length;check(n<=marker.length);chunks.push(Buffer.from(chunk));}check(n===marker.length&&Buffer.concat(chunks).equals(marker));
  return {state:'stable_enrollment_resources_initialized_verified',customer_ref:config.customerRef,origin:config.origin,role_expires:expiry,worker:plan.worker,worker_deployed:false,publication_authorized:false,commercial_approved:false};
 }catch{throw Error('Stable enrollment NOT completed: '+phase+'. Inspect exact resource state; do not retry or overwrite.');}finally{client.destroy?.();}
}
if(process.argv[1]===fileURLToPath(import.meta.url)){
 try{
  check(process.argv.length===12);
  const [configPath,root,record,reviewer,owner,reviewPin,ownerPin,php,verifier,confirm]=process.argv.slice(2);
  const cfg=JSON.parse(await safeRead(configPath,16384));
  const result=await bootstrapStableEnrollment(cfg,{root,record,reviewer,owner,reviewPin,ownerPin,php,verifier},fileURLToPath(new URL('.',import.meta.url)),process.env,confirm);
  console.log(JSON.stringify(result,null,2));
 }catch(e){console.error(e instanceof Error&&e.message.startsWith('Stable enrollment NOT completed:')?e.message:'Stable enrollment initialization rejected. No mutation is authorized.');process.exitCode=1;}
}
