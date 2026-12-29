// One supervised Stable device and one isolated synthetic Beta seat. No
// commercial/public downloads, broad enrollment or HTTP publication endpoints.
import {createGateway,SqlStore,R2Objects,sha256} from './core.mjs';
import {stableIdentity,stableMarker,stableMarkerKey} from './provider-stable-enrollment.mjs';
import {supportAdminAsset} from './support-admin.mjs';
const hex=/^[a-f0-9]{64}$/;
const deny=(status=503,code='private_pilot_disabled')=>new Response(JSON.stringify({error:code}),{status,headers:{'Content-Type':'application/json; charset=utf-8','Cache-Control':'private, no-store','X-Content-Type-Options':'nosniff','Referrer-Policy':'no-referrer'}});
const check=ok=>{if(!ok)throw Error('dedicated private pilot identity required');};
export const pilotMarkerKey=()=> 'pos-private-pilot/identity.json';
export function privatePilotIdentity(input){
  const e=stableIdentity(input);
  const {betaRootPin,reviewPin,ownerPin}=input;
  const pins=[e.stable_root_pin,e.pilot_id,e.delivery_pin,betaRootPin,reviewPin,ownerPin];
  check(pins.every(x=>typeof x==='string'&&hex.test(x))&&new Set(pins).size===pins.length);
  const betaCustomer='stg-pilot-'+e.pilot_id.slice(0,16);
  check(e.customer_ref!==betaCustomer&&!e.customer_ref.startsWith('stg-'));
  return {...e,purpose:'pos-private-supervised-publication',beta_customer_ref:betaCustomer,beta_root_pin:betaRootPin,review_pin:reviewPin,owner_pin:ownerPin};
}
export function pilotMarker(input){return JSON.stringify(privatePilotIdentity(input))+'\n';}
async function verifyMarker(bucket,key,marker,digest){
  const obj=await bucket.get(key),bytes=new TextEncoder().encode(marker);
  check(obj?.size===bytes.length&&obj.checksums?.sha256);
  check([...new Uint8Array(obj.checksums.sha256)].map(b=>b.toString(16).padStart(2,'0')).join('')===digest);
  check(await obj.text()===marker);
}
export async function verifyPrivatePilotBindings({db,bucket,...input}){
  const i=privatePilotIdentity(input),enrollment=stableMarker(input),marker=pilotMarker(input),
    enrollmentSha=await sha256(enrollment),markerSha=await sha256(marker),s=new SqlStore(db);
  // Both immutable identities and policy are joined. Do not accept the old
  // enrollment-only database or a provider-staging database.
  const row=await s.one(`SELECT e.pilot_id,e.origin,e.marker_sha,e.stable_root_pin,e.delivery_pin,e.customer_ref,
    p.beta_customer_ref,p.marker_sha AS pilot_marker_sha,p.beta_root_pin,p.review_pin,p.owner_pin
    FROM stable_enrollment_identity e JOIN private_pilot_identity p ON p.id=e.id AND p.pilot_id=e.pilot_id
      JOIN publisher_policy a ON a.id=e.id AND a.stable_root_pin=e.stable_root_pin AND a.beta_root_pin=p.beta_root_pin AND a.review_pin=p.review_pin AND a.owner_pin=p.owner_pin WHERE e.id=1`);
  check(row?.pilot_id===i.pilot_id&&row.origin===i.origin&&row.marker_sha===enrollmentSha&&row.stable_root_pin===i.stable_root_pin&&row.delivery_pin===i.delivery_pin&&row.customer_ref===i.customer_ref&&row.beta_customer_ref===i.beta_customer_ref&&row.pilot_marker_sha===markerSha&&row.beta_root_pin===i.beta_root_pin&&row.review_pin===i.review_pin&&row.owner_pin===i.owner_pin);
  const customers=await s.all('SELECT id,channel FROM customers ORDER BY channel');
  check(customers.length===2&&customers[0].id===i.beta_customer_ref&&customers[0].channel==='beta'&&customers[1].id===i.customer_ref&&customers[1].channel==='stable');
  await verifyMarker(bucket,stableMarkerKey(),enrollment,enrollmentSha);
  await verifyMarker(bucket,pilotMarkerKey(),marker,markerSha);
  return s;
}
export default {async fetch(req,env){
  if(env.POS_GATEWAY_MODE!=='supervised-private-pilot'||!env.STABLE_DB||!env.STABLE_PACKAGES||env.STAGING_DB||env.STAGING_PACKAGES||env.DB||env.PACKAGES)return deny();
  try{
    const u=new URL(req.url),origin=env.POS_STABLE_ORIGIN;
    const asset=['/admin','/admin/app.js','/admin/style.css'].includes(u.pathname);
    const routes=['/v1/private/enroll','/v1/private/check','/v1/private/rotate','/v1/private/grants','/v1/support/activation','/v1/support/revoke','/v1/support/overview'];
    const download=/^\/v1\/private\/download\/[a-f0-9]{64}$/.test(u.pathname);
    if(u.origin!==origin||u.search||u.hash||(!asset&&!download&&!routes.includes(u.pathname)))return deny(404,'not_found');
    const ip=req.headers.get('CF-Connecting-IP');
    if(!ip||!/^[0-9a-fA-F:.]{3,45}$/.test(ip))return deny();
    const store=await verifyPrivatePilotBindings({db:env.STABLE_DB,bucket:env.STABLE_PACKAGES,pilotId:env.POS_STABLE_ID,origin,stableRootPin:env.POS_STABLE_ROOT_PIN,deliveryPin:env.POS_STABLE_DELIVERY_PIN,customerRef:env.POS_STABLE_CUSTOMER_REF,account:env.POS_STABLE_WORKERS_DEV_ACCOUNT,betaRootPin:env.POS_PILOT_BETA_ROOT_PIN,reviewPin:env.POS_PILOT_REVIEW_PIN,ownerPin:env.POS_PILOT_OWNER_PIN});
    // Reuse support UI but NOT owner/customer creation. Both seats have
    // separate customer-scoped credentials.
    if(asset)return req.method==='GET'?supportAdminAsset(u.pathname,false,'private-pilot'):deny(405,'method_not_allowed');
    return createGateway({store,objects:new R2Objects(env.STABLE_PACKAGES),origin,remoteIdentity:()=>ip,adminUI:true,ownerUI:false})(req);
  }catch{return deny();}
}};
