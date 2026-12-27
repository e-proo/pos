// Separate provider-staging entrypoint, never a switch to customer production.
// No administrative/publisher endpoint. Do not deploy until the administrator
// transport and dedicated provider resource/recovery workflow are accepted.
import {createGateway,SqlStore,R2Objects,sha256} from './core.mjs';
const HEX=/^[a-f0-9]{64}$/;
const originPattern=/^https:\/\/pos-staging\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/;
const accountLabel=/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
const deny=(status=503,code='staging_disabled')=>new Response(JSON.stringify({error:code}),{status,headers:{'Content-Type':'application/json; charset=utf-8','Cache-Control':'private, no-store','X-Content-Type-Options':'nosniff','Referrer-Policy':'no-referrer'}});
const requireTruth=(value)=>{if(!value)throw Error('dedicated staging identity required');};
export const markerKey=()=> 'pos-staging/identity.json';
// A workers.dev route is allowed ONLY for an isolated staging identity whose
// exact worker name is derived from the stage ID. Never accept a generic
// workers.dev, preview/version hostname, wildcard, path, port or redirect.
export function stagingOriginKind(stageId,origin){
  requireTruth(typeof stageId==='string'&&stageId.length===64&&HEX.test(stageId)&&typeof origin==='string'&&origin.length<=253+8&&new URL(origin).origin===origin);
  const name='pos-staging-'+stageId.slice(0,16);
  const prefix='https://'+name+'.',suffix='.workers.dev';
  if(origin.startsWith(prefix)&&origin.endsWith(suffix)){
    const account=origin.slice(prefix.length,-suffix.length);
    requireTruth(accountLabel.test(account)&&origin===prefix+account+suffix);
    return {kind:'workers-dev-staging',account};
  }
  requireTruth(originPattern.test(origin)&&!origin.includes('..')&&!origin.endsWith(suffix));
  return {kind:'custom-domain',account:null};
}
// Used at every external administrative entry and the Worker ingress.
export function selectStagingRoute(stageId,origin,mode,account){
  const route=stagingOriginKind(stageId,origin);
  requireTruth(route.kind==='workers-dev-staging'
    ? mode===route.kind&&account===route.account
    : (mode===undefined||mode==='custom-domain')&&account===undefined);
  return route;
}
export function stagingMarker({stageId,origin,betaRootPin}){
  requireTruth(typeof betaRootPin==='string'&&betaRootPin.length===64&&HEX.test(betaRootPin));
  stagingOriginKind(stageId,origin);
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
    const adminUI=env.POS_STAGING_ADMIN_UI==='enabled';
    const ownerUI=adminUI&&env.POS_STAGING_OWNER_UI==='enabled';
    const adminAsset=adminUI&&['/admin','/admin/app.js','/admin/style.css'].includes(u.pathname);
    if(u.origin!==origin||(!/^\/v1\/(?:private|support)\//.test(u.pathname)&&!(ownerUI&&/^\/v1\/owner\//.test(u.pathname))&&!adminAsset))return deny(404,'not_found');
    // Legacy custom-domain mode has no alternate route; workers.dev always
    // requires an explicit matched opt-in in the dedicated worker config.
    selectStagingRoute(stageId,origin,env.POS_STAGING_ROUTE_MODE,env.POS_STAGING_WORKERS_DEV_ACCOUNT);
    // Only the configured exact Cloudflare HTTPS origin and ingress identity.
    // A missing ingress identity never falls back to local-test.
    const ip=req.headers.get('CF-Connecting-IP');
    if(!ip||!/^[0-9a-fA-F:.]{3,45}$/.test(ip))return deny();
    const store=await verifyStagingBindings({db:env.STAGING_DB,bucket:env.STAGING_PACKAGES,stageId,origin,betaRootPin});
    return createGateway({store,objects:new R2Objects(env.STAGING_PACKAGES),origin,remoteIdentity:()=>ip,adminUI,ownerUI})(req);
  }catch{return deny();}
}};
