// Local-only renderer. No Cloudflare calls, no token or private key input.
// The operator must independently verify the signed one-device record, root
// and account/empty-resource ownership before applying anything.
import {readFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import {stableIdentity,stableMarker,stableMarkerKey} from './provider-stable-enrollment.mjs';
import {sha256} from './core.mjs';
function check(ok){if(!ok)throw Error('invalid supervised Stable enrollment plan');}
const fields=['format','pilotId','origin','stableRootPin','deliveryPin','customerRef','account','accountId','databaseId','bucketName'];
export async function renderStableEnrollmentPlan(input){
 check(input&&typeof input==='object'&&!Array.isArray(input)&&Object.keys(input).sort().join(',')===fields.sort().join(',')&&input.format===1);
 const identity=stableIdentity(input);
 const name='pos-stable-enroll-'+identity.pilot_id.slice(0,16);
 check(typeof input.accountId==='string'&&/^[a-f0-9]{32}$/.test(input.accountId)&&typeof input.databaseId==='string'&&/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(input.databaseId)&&input.bucketName===name);
 const marker=stableMarker(input),markerSha=await sha256(marker);
 return {state:'local_enrollment_plan_only',scope:'one-supervised-customer-device',publication_authorized:false,commercial_approved:false,
  schema_files:['schema.sql','provider-stable-enrollment-schema.sql'],
  statements:[
   {sql:'INSERT INTO stable_enrollment_identity VALUES(1,?,?,?,?,?,?)',params:[identity.pilot_id,identity.origin,markerSha,identity.stable_root_pin,identity.delivery_pin,identity.customer_ref]},
   {sql:"INSERT INTO customers(id,active,channel) VALUES(?,1,'stable')",params:[identity.customer_ref]}
  ],
  marker:{key:stableMarkerKey(),content:marker,sha256:markerSha,only_if_absent:true},
  worker:{name,main:'provider-stable-enrollment.mjs',compatibility_date:'2026-12-01',account_id:input.accountId,workers_dev:true,preview_urls:false,routes:[],
   vars:{POS_GATEWAY_MODE:'supervised-stable-enrollment',POS_STABLE_ID:identity.pilot_id,POS_STABLE_ORIGIN:identity.origin,POS_STABLE_ROOT_PIN:identity.stable_root_pin,POS_STABLE_DELIVERY_PIN:identity.delivery_pin,POS_STABLE_CUSTOMER_REF:identity.customer_ref,POS_STABLE_WORKERS_DEV_ACCOUNT:input.account},
   d1_databases:[{binding:'STABLE_DB',database_name:name,database_id:input.databaseId}],r2_buckets:[{binding:'STABLE_PACKAGES',bucket_name:input.bucketName}]}
 };
}
if(process.argv[1]===fileURLToPath(import.meta.url)){
 try{
  check(process.argv.length===3);
  const raw=await readFile(process.argv[2]);check(raw.length<=16384);
  const plan=await renderStableEnrollmentPlan(JSON.parse(raw));
  console.log(JSON.stringify(plan,null,2));
 }catch{console.error('Local plan rejected. No resource was changed.');process.exitCode=1;}
}
