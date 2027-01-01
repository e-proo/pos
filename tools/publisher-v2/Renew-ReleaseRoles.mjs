import {readFile,lstat} from 'node:fs/promises';
import {resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {renderPrivatePilotMigrationPlan,renderPrivatePilotRolePlan,parsePrivatePilotConfig} from './provider-private-pilot-cli.mjs';
import {openProvider} from './pilot-provider-operator.mjs';
const check=(b,m)=>{if(!b)throw Error(m)};
const canonical=v=>Array.isArray(v)?'['+v.map(canonical).join(',')+']':v!==null&&typeof v==='object'?'{'+Object.keys(v).sort().map(k=>JSON.stringify(k)+':'+canonical(v[k])).join(',')+'}':JSON.stringify(v);
const eq=(a,b)=>canonical(a)===canonical(b),q=(sql,params=[])=>({sql,params});
const stable='cashier-7050-01',beta='stg-pilot-fbb0a9a3055a464a';
const device='ff65f990527ff6cba886c24df6a54ebc7052ba085bedfbf731da2a6fcfa6a9e4';
const DB='b5fe2a98-29ec-4aba-8e76-c10896dcd1d1',BUCKET='pos-stable-enroll-fbb0a9a3055a464a';
const ROLES=['builder','approver','publisher'];
async function read(path){const x=await lstat(path);check(x.isFile()&&!x.isSymbolicLink()&&x.size>0&&x.size<=16384,'invalid local plan');return JSON.parse(await readFile(path));}
const identityQuery=q('SELECT * FROM stable_enrollment_identity WHERE id=1');
const pilotQuery=q('SELECT * FROM private_pilot_identity WHERE id=1');
const policyQuery=q('SELECT * FROM publisher_policy WHERE id=1');
const customersQuery=q('SELECT id,active,channel FROM customers ORDER BY id');
const betaDevice='3b04f6e529a636a95332fd668fc7325305bbe1db093b6118e1895dc01bc4eb22';
const deviceQuery=q('SELECT id,customer_id,channel,active,expires,credential_hash,activation_id,cohort,created,replaces FROM devices WHERE customer_id IN (?,?) ORDER BY id',[stable,beta]);
function verifyIdentity(rows,config,plan,now){
 const [i,p,a,c,d]=rows.map(x=>x.results);
 check(i.length===1&&i[0].pilot_id===config.pilotId&&i[0].origin===config.origin&&i[0].marker_sha===plan.existing_enrollment_marker.sha256&&i[0].customer_ref===stable&&i[0].stable_root_pin===config.stableRootPin&&i[0].delivery_pin===config.deliveryPin,'existing enrollment identity differs');
 check(p.length===1&&p[0].pilot_id===config.pilotId&&p[0].beta_customer_ref===beta&&p[0].marker_sha===plan.marker.sha256&&p[0].beta_root_pin===config.betaRootPin&&p[0].review_pin===config.reviewPin&&p[0].owner_pin===config.ownerPin,'private pilot identity differs');
 check(a.length===1&&a[0].stable_root_pin===config.stableRootPin&&a[0].beta_root_pin===config.betaRootPin&&a[0].review_pin===config.reviewPin&&a[0].owner_pin===config.ownerPin,'authority policy differs');
 check(c.length===2&&c.some(x=>x.id===stable&&x.channel==='stable'&&x.active===1)&&c.some(x=>x.id===beta&&x.channel==='beta'&&x.active===1),'customer inventory differs');
 check(d.length===2&&d.some(x=>x.id===device&&x.customer_id===stable&&x.channel==='stable'&&x.active===1&&x.expires>now)&&d.some(x=>x.id===betaDevice&&x.customer_id===beta&&x.channel==='beta'&&x.active===1&&x.expires>now),'registered pilot device identities differ');
 return d;
}
export async function provision(configInput,channel,requests,provider,confirm,now=Math.floor(Date.now()/1000)){
 check(['beta','stable'].includes(channel)&&confirm==='--confirm-network-release-role-renewal','explicit scoped role renewal approval required');
 const config=await parsePrivatePilotConfig(configInput),plan=await renderPrivatePilotMigrationPlan(config);
 check(config.databaseId===DB&&config.bucketName===BUCKET&&config.customerRef===stable&&config.accountId==='6247d7589ca8b5fdf10b5aadfb5278b2'&&config.pilotId==='fbb0a9a3055a464a8956f0cf1d5380ac713d73b407a670f84ce92b2b0b079221','wrong dedicated pilot identity');
 check(Array.isArray(requests)&&requests.length===3&&ROLES.every(r=>requests.filter(x=>x.role===r).length===1)&&requests.every(x=>x.channel===channel&&x.expires>now+300&&x.expires<=now+43200)&&new Set(requests.map(x=>x.actor)).size===3&&new Set(requests.map(x=>x.digest)).size===3,'expected three independent short-lived publication roles');
 const rolePlans=await Promise.all(requests.map(x=>renderPrivatePilotRolePlan(config,x,now)));
 const meta=await provider.metadata();check(meta.uuid===DB&&meta.name===BUCKET,'remote D1 differs');
 check(await provider.readMarker(plan.existing_enrollment_marker)&&await provider.readMarker(plan.marker),'private storage markers differ');
 const base=[identityQuery,pilotQuery,policyQuery,customersQuery,deviceQuery];
 const counts=q('SELECT count(*) publishers FROM publisher_accounts WHERE id LIKE ? AND active=1 AND expires>?',['pilot-'+channel+'-%',now]);
 const before=await provider.batch([...base,counts]);
 const original=verifyIdentity(before.slice(0,5),config,plan,now);
 check(before[5].results.length===1&&before[5].results[0].publishers===0,'existing active publication roles; inspect instead of duplicating');
 const readback=requests.map(x=>q('SELECT id,role,credential_hash,active,expires FROM publisher_accounts WHERE id=?',[x.actor]));
 // Each role insert is independently guarded against a concurrent active role.
 const inserts=rolePlans.map((x,i)=>{const a=requests[i];check(x.statement.sql==='INSERT INTO publisher_accounts(id,role,credential_hash,active,expires) VALUES(?,?,?,1,?)','unexpected role plan');return q('INSERT INTO publisher_accounts(id,role,credential_hash,active,expires) SELECT ?,?,?,1,? WHERE NOT EXISTS (SELECT 1 FROM publisher_accounts WHERE id LIKE ? AND role=? AND active=1 AND expires>?)',[...x.statement.params,'pilot-'+channel+'-%',a.role,now]);});
 const result=await provider.batch([...inserts,...base,...readback]);
 check(result.slice(0,3).every(x=>x.meta.changes===1),'role insert uncertain; do not retry');
 check(eq(verifyIdentity(result.slice(3,8),config,plan,now),original),'cashier registration differs');
 for(let i=0;i<requests.length;i++){
  const x=requests[i],rows=result[8+i].results;check(rows.length===1,'role readback missing');
  const r=rows[0];check(r.id===x.actor&&r.credential_hash===x.digest&&r.active===1&&r.expires===x.expires&&r.role===x.role,'role readback differs');
 }
 return {state:'private_network_release_roles_renewed',channel,roles:requests.map(({role,actor,expires})=>({role,actor,expires})),devices_preserved:true,stable_device_preserved:true,commercial:false,publication:false};
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 let provider;
 try{const [configFile,channel,requestsFile,confirmation,...rest]=process.argv.slice(2);check(rest.length===0&&confirmation==='--confirm-network-release-role-renewal','explicit approval required');const config=await read(configFile),requests=await read(requestsFile);provider=openProvider(config,process.env);const result=await provision(config,channel,requests,provider,confirmation);console.log(JSON.stringify(result,null,2));}
 catch(e){console.error('Private network release role renewal not confirmed: '+String(e.message).slice(0,180)+'. Do not retry a mutation without checking remote state.');process.exitCode=1;}
 finally{provider?.close();}
}
