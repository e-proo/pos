// Separate provider-staging entrypoint, never a switch to customer production.
// No administrative/publisher endpoint. Do not deploy until the administrator
// transport and dedicated provider resource/recovery workflow are accepted.
import {createGateway,SqlStore,R2Objects,sha256} from './core.mjs';
const HEX=/^[a-f0-9]{64}$/;
const originPattern=/^https:\/\/pos-staging\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/;
const deny=(status=503,code='staging_disabled')=>new Response(JSON.stringify({error:code}),{status,headers:{'Content-Type':'application/json; charset=utf-8','Cache-Control':'private, no-store','X-Content-Type-Options':'nosniff','Referrer-Policy':'no-referrer'}});
const requireTruth=(value)=>{if(!value)throw Error('dedicated staging identity required');};
export const markerKey=()=> 'pos-staging/identity.json';
export function stagingMarker({stageId,origin,betaRootPin}){
  requireTruth(HEX.test(stageId)&&HEX.test(betaRootPin)&&originPattern.test(origin)&&!origin.includes('..')&&!origin.endsWith('.workers.dev'));
  return JSON.stringify({purpose:'pos-provider-staging',stage_id:stageId,origin,beta_root_pin:betaRootPin})+'\n';
}
export async function verifyStagingBindings({db,bucket,stageId,origin,betaRootPin}){
  const marker=stagingMarker({stageId,origin,betaRootPin});
  const expected=await sha256(marker), store=new SqlStore(db);
  const row=await store.one(`SELECT i.stage_id,i.origin,i.marker_sha,i.beta_root_pin
    FROM provider_staging_identity i JOIN publisher_policy p ON p.id=1 AND p.beta_root_pin=i.beta_root_pin WHERE i.id=1`);
  requireTruth(row?.stage_id===stageId&&row.origin===origin&&row.marker_sha===expected&&row.beta_root_pin===betaRootPin);
  const obj=await bucket.get(markerKey());
  requireTruth(obj?.size===new TextEncoder().encode(marker).length);
  const digest=obj.checksums?.sha256;
  requireTruth(digest&&[...new Uint8Array(digest)].map(b=>b.toString(16).padStart(2,'0')).join('')===expected);
  const bytes=await obj.text();
  requireTruth(bytes===marker&&await sha256(bytes)===expected);
  return store;
}
export default {async fetch(req,env){
  if(env.POS_GATEWAY_MODE!=='provider-staging'||!env.STAGING_DB||!env.STAGING_PACKAGES||env.DB||env.PACKAGES)return deny();
  const origin=env.POS_STAGING_ORIGIN,stageId=env.POS_STAGING_ID,betaRootPin=env.POS_STAGING_BETA_ROOT_PIN;
  try{
    const u=new URL(req.url);
    if(u.origin!==origin||!/^\/v1\/(?:private|support)\//.test(u.pathname))return deny(404,'not_found');
    // This deployment must be reached directly at the configured Cloudflare
    // custom hostname; a missing ingress identity never falls back to local-test.
    const ip=req.headers.get('CF-Connecting-IP');
    if(!ip||!/^[0-9a-fA-F:.]{3,45}$/.test(ip))return deny();
    const store=await verifyStagingBindings({db:env.STAGING_DB,bucket:env.STAGING_PACKAGES,stageId,origin,betaRootPin});
    return createGateway({store,objects:new R2Objects(env.STAGING_PACKAGES),origin,remoteIdentity:()=>ip})(req);
  }catch{return deny();}
}};
