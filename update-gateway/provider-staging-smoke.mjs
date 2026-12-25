// Explicitly authorized provider field smoke for one synthetic staging device.
// No publication, no customer POS data, no production target, no key creation.
// The caller supplies independently approved archive SHA/bytes, not values
// copied from the gateway under test. Credentials and raw URLs are never output.
import {readFile,lstat} from 'node:fs/promises';
import {resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createHash,randomBytes} from 'node:crypto';
import {parseStagingConfig,runStaging} from './provider-staging-cli.mjs';
const HEX=/^[a-f0-9]{64}$/,ID=/^[a-zA-Z0-9_-]{1,100}$/;
const requireTrue=v=>{if(!v)throw Error('staging smoke result not confirmed');};
const digest=x=>createHash('sha256').update(x).digest('hex');
function exactGrant(origin,g,sha,bytes){
  const u=new URL(g.url);requireTrue(u.origin===origin&&/^\/v1\/private\/download\/[a-f0-9]{64}$/.test(u.pathname)&&!u.search&&!u.hash&&!u.username&&!u.password);
  requireTrue(/^Bearer [a-f0-9]{64}$/.test(g.authorization)&&g.sha256===sha&&g.bytes===bytes);
  return {url:u.toString(),authorization:g.authorization};
}
export async function runStagingNetworkSmoke({config,customer,release,name,expectedSha,expectedBytes,supportToken,preflight,fetchImpl=fetch,confirm=false}){
  const {origin}=parseStagingConfig(config);
  requireTrue(confirm&&/^stg-[A-Za-z0-9_-]{1,96}$/.test(customer)&&ID.test(release)&&/^p(?:[0-9]|1[0-5])\.zip$/.test(name)&&HEX.test(expectedSha)&&Number.isSafeInteger(expectedBytes)&&expectedBytes>=2&&expectedBytes<=1073741824&&HEX.test(supportToken)&&typeof preflight==='function');
  const verified=await preflight();requireTrue(verified?.state==='staging_resource_identity_confirmed'&&verified.commercial===false);
  const started=Date.now(),token=randomBytes(32).toString('hex');
  let device=null,enrolled=false,revoked=false,grant=null,downloaded=0;
  const call=async(route,body,bearer)=>{
    const resp=await fetchImpl(origin+'/v1/'+route,{method:'POST',redirect:'error',headers:{'Content-Type':'application/json',...(bearer?{Authorization:'Bearer '+bearer}:{})},body:JSON.stringify(body),signal:AbortSignal.timeout(30000)});
    return resp;
  };
  async function json(resp,status){
    requireTrue(resp.status===status&&/^application\/json(?:;|$)/i.test(resp.headers.get('content-type')??'')&&resp.body);
    // Gateway metadata must be small; bound by streaming rather than trusting Content-Length.
    const r=resp.body.getReader();let n=0;const chunks=[];
    try{for(;;){const {done,value}=await r.read();if(done)break;n+=value.length;if(n>65536){await r.cancel();throw Error('staging metadata too large');}chunks.push(Buffer.from(value));}}finally{r.releaseLock();}
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
  }
  const newGrant=async()=>{
    const data=await json(await call('private/grants',{release,name},token),201);
    return exactGrant(origin,data,expectedSha,expectedBytes);
  };
  const hasher=createHash('sha256');
  async function consume(g,start,end){
    const r=await fetchImpl(g.url,{method:'GET',redirect:'error',headers:{Authorization:g.authorization,Range:`bytes=${start}-${end}`,'If-Range':'"sha256-'+expectedSha+'"'},signal:AbortSignal.timeout(300000)});
    const length=end-start+1;
    requireTrue(r.status===206&&r.headers.get('Content-Range')===`bytes ${start}-${end}/${expectedBytes}`&&r.headers.get('ETag')==='"sha256-'+expectedSha+'"'&&Number(r.headers.get('Content-Length'))===length&&r.body);
    let part=0;
    for await(const chunk of r.body){part+=chunk.length;requireTrue(part<=length);hasher.update(chunk);}
    requireTrue(part===length);downloaded+=part;
  }
  try{
    const issued=await json(await call('support/activation',{customer,replace:null},supportToken),201);
    requireTrue(HEX.test(issued.device)&&HEX.test(issued.code));device=issued.device;
    const identity=await json(await call('private/enroll',{code:issued.code,credential_sha256:digest(token)}),201);
    requireTrue(identity.device===device&&identity.channel==='beta');enrolled=true;
    const check=await json(await call('private/check',{},token),200);
    requireTrue(check.state==='available'&&check.visibility==='private'&&check.channel==='beta'&&check.release===release&&check.device===device&&Array.isArray(check.files));
    const matches=check.files.filter(f=>f.name===name);
    requireTrue(matches.length===1&&matches[0].sha===expectedSha&&matches[0].bytes===expectedBytes);
    grant=await newGrant();const middle=Math.floor(expectedBytes/2);
    await consume(grant,0,middle-1);
    // New grant on re-connect/resume; exact SHA and ETag preserved.
    grant=await newGrant();await consume(grant,middle,expectedBytes-1);
    requireTrue(downloaded===expectedBytes&&hasher.digest('hex')===expectedSha);
    const revoke=await json(await call('support/revoke',{device},supportToken),200);requireTrue(revoke.state==='revoked');revoked=true;
    const denied=await call('private/check',{},token);requireTrue(denied.status===401);await denied.body?.cancel();
    const old=await fetchImpl(grant.url,{method:'GET',redirect:'error',headers:{Authorization:grant.authorization,Range:'bytes=0-0'},signal:AbortSignal.timeout(30000)});requireTrue(old.status===404);await old.body?.cancel();
    return {format:1,kind:'provider_staging_http_smoke',mode:'provider-staging',commercial:false,
      archive_sha256:expectedSha,archive_bytes:downloaded,range_resume_verified:true,device_revoked:true,revoked_grant_denied:true,elapsed_ms:Date.now()-started};
  }catch{
    // Revoke only the freshly issued synthetic device. If the activation or
    // enrolment response is lost, never replace an existing device. The
    // support operator can investigate exact server state; no blind retry.
    if(device&&!revoked){
      try{const r=await call('support/revoke',{device},supportToken);revoked=r.status===200;await r.body?.cancel();}catch{}
    }
    const error=Error('Staging smoke failed; inspect the isolated provider before retry.');error.cleanupConfirmed=revoked;error.enrollmentConfirmed=enrolled;throw error;
  }
}
async function main(args){
  requireTrue(args.length===7&&args[6]==='--confirm-staging-smoke');
  const [cfg,keys,customer,release,name,archiveIdentity]=args;
  // Single reviewed identity file, exact shape and public SHA/bytes only.
  const bounded=async(path,max)=>{const stat=await lstat(path);requireTrue(stat.isFile()&&!stat.isSymbolicLink()&&stat.size>0&&stat.size<=max);return JSON.parse(await readFile(path,'utf8'));};
  const config=await bounded(cfg,16384),identity=await bounded(archiveIdentity,16384);
  requireTrue(identity&&Object.keys(identity).sort().join(',')==='bytes,sha256');
  return runStagingNetworkSmoke({config,customer,release,name,expectedSha:identity.sha256,expectedBytes:identity.bytes,supportToken:process.env.POS_STAGING_SUPPORT_TOKEN??'',confirm:true,
    preflight:()=>runStaging([cfg,keys,'preflight'])});
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
  try{console.log(JSON.stringify(await main(process.argv.slice(2))));}
  catch(e){console.error(JSON.stringify({state:'not_confirmed',commercial:false,cleanup_confirmed:e.cleanupConfirmed??false,enrollment_confirmed:e.enrollmentConfirmed??false}));process.exitCode=1;}
}
