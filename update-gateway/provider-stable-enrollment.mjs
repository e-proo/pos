// Dedicated supervised Stable enrollment service. Deliberately no publication.
// This is distinct from provider-staging and never accepts its resource bindings.
import {createGateway,SqlStore,R2Objects,sha256} from './core.mjs';
import {supportAdminAsset} from './support-admin.mjs';
const hex=/^[a-f0-9]{64}$/;
const ref=/^[a-z0-9][a-z0-9_-]{0,63}$/;
const label=/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
const deny=(status=503,code='stable_enrollment_disabled')=>new Response(JSON.stringify({error:code}),{status,headers:{'Content-Type':'application/json; charset=utf-8','Cache-Control':'private, no-store','X-Content-Type-Options':'nosniff','Referrer-Policy':'no-referrer'}});
function check(ok){if(!ok)throw Error('dedicated Stable enrollment identity required');}
export const stableMarkerKey=()=> 'pos-stable-enrollment/identity.json';
export function stableIdentity({pilotId,origin,stableRootPin,deliveryPin,customerRef,account}){
  check([pilotId,stableRootPin,deliveryPin].every(x=>typeof x==='string'&&hex.test(x))&&new Set([pilotId,stableRootPin,deliveryPin]).size===3);
  check(typeof customerRef==='string'&&ref.test(customerRef)&&typeof account==='string'&&label.test(account));
  const name='pos-stable-enroll-'+pilotId.slice(0,16);
  check(origin==='https://'+name+'.'+account+'.workers.dev');
  return {purpose:'pos-supervised-stable-enrollment',pilot_id:pilotId,origin,stable_root_pin:stableRootPin,delivery_pin:deliveryPin,customer_ref:customerRef};
}
export function stableMarker(input){return JSON.stringify(stableIdentity(input))+'\n';}
export async function verifyStableEnrollment({db,bucket,...input}){
  const marker=stableMarker(input),identity=stableIdentity(input),digest=await sha256(marker),s=new SqlStore(db);
  const row=await s.one('SELECT * FROM stable_enrollment_identity WHERE id=1');
  check(row?.pilot_id===identity.pilot_id&&row.origin===identity.origin&&row.marker_sha===digest&&row.stable_root_pin===identity.stable_root_pin&&row.delivery_pin===identity.delivery_pin&&row.customer_ref===identity.customer_ref);
  // Even a privileged accidental publication in this enrollment-only DB is
  // fail-closed. Changing the schema or opening distribution is a separate reviewed change.
  check(!(await s.one('SELECT 1 FROM releases LIMIT 1'))&&!(await s.one('SELECT 1 FROM publisher_accounts LIMIT 1'))&&!(await s.one('SELECT 1 FROM publisher_policy LIMIT 1')));
  const obj=await bucket.get(stableMarkerKey());
  check(obj?.size===new TextEncoder().encode(marker).length&&obj.checksums?.sha256);
  check([...new Uint8Array(obj.checksums.sha256)].map(b=>b.toString(16).padStart(2,'0')).join('')===digest);
  check(await obj.text()===marker);
  return s;
}
export default {async fetch(req,env){
  if(env.POS_GATEWAY_MODE!=='supervised-stable-enrollment'||!env.STABLE_DB||!env.STABLE_PACKAGES||env.STAGING_DB||env.STAGING_PACKAGES||env.DB||env.PACKAGES)return deny();
  try{
    const u=new URL(req.url),origin=env.POS_STABLE_ORIGIN;
    const asset=['/admin','/admin/app.js','/admin/style.css'].includes(u.pathname);
    const routes=['/v1/private/enroll','/v1/private/check','/v1/private/rotate','/v1/support/activation','/v1/support/revoke','/v1/support/overview'];
    if(u.origin!==origin||u.search||u.hash||(!asset&&!routes.includes(u.pathname)))return deny(404,'not_found');
    const ip=req.headers.get('CF-Connecting-IP');
    if(!ip||!/^[0-9a-fA-F:.]{3,45}$/.test(ip))return deny();
    const store=await verifyStableEnrollment({db:env.STABLE_DB,bucket:env.STABLE_PACKAGES,pilotId:env.POS_STABLE_ID,origin,stableRootPin:env.POS_STABLE_ROOT_PIN,deliveryPin:env.POS_STABLE_DELIVERY_PIN,customerRef:env.POS_STABLE_CUSTOMER_REF,account:env.POS_STABLE_WORKERS_DEV_ACCOUNT});
    if(asset)return req.method==='GET'?supportAdminAsset(u.pathname,false,true):deny(405,'method_not_allowed');
    return createGateway({store,objects:new R2Objects(env.STABLE_PACKAGES),origin,remoteIdentity:()=>ip,adminUI:true,ownerUI:false})(req);
  }catch{return deny();}
}};
