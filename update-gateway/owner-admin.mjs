// Optional staging-only customer management. Independent owner credential;
// support/device/publisher credentials are deliberately not accepted.
const customerId=/^stg-customer-[a-z0-9][a-z0-9_-]{0,63}$/;
const fields=(v,k)=>v&&typeof v==='object'&&!Array.isArray(v)&&Object.keys(v).sort().join(',')===k.slice().sort().join(',');
const valid=v=>typeof v==='string'&&customerId.test(v);
export function validOwnerAction(route,v){
 if(route==='overview')return (fields(v,['after'])||fields(v,['after','search'])&&(v.search===null||typeof v.search==='string'&&/^[a-z0-9_-]{1,77}$/.test(v.search)))&&(v.after===null||valid(v.after));
 if(route==='customer-create')return fields(v,['customer','confirm'])&&valid(v.customer)&&v.confirm==='CREATE '+v.customer;
 return route==='customer-status'&&fields(v,['customer','active','expected_active','confirm'])&&valid(v.customer)&&typeof v.active==='boolean'&&typeof v.expected_active==='boolean'&&v.active!==v.expected_active&&v.confirm===(v.active?'ENABLE ':'SUSPEND ')+v.customer;
}
export async function ownerAuthenticate(store,digest,now){return store.one('SELECT id,credential_hash FROM owner_admin_accounts WHERE credential_hash=? AND active=1 AND issued_at<=? AND expires>?',digest,now,now);}
const auth='EXISTS(SELECT 1 FROM owner_admin_accounts a WHERE a.id=? AND a.credential_hash=? AND a.active=1 AND a.issued_at<=? AND a.expires>?)';
export async function ownerAction(store,actor,route,v,now){
 const scope=[actor.id,actor.credential_hash,now,now];
 if(route==='overview'){
  const rows=await store.all(`SELECT c.id,c.active,c.channel,(SELECT count(*) FROM devices d WHERE d.customer_id=c.id) AS device_count FROM customers c WHERE c.id GLOB 'stg-customer-*' AND c.channel='beta' AND ${auth} AND (? IS NULL OR c.id>?) AND (? IS NULL OR substr(c.id,1,length(?))=?) ORDER BY c.id LIMIT 51`,...scope,v.after,v.after,v.search??null,v.search??null,v.search??null);
  const audit=await store.all(`SELECT at,customer_id,action,previous_active,new_active FROM owner_customer_audit WHERE ${auth} ORDER BY id DESC LIMIT 25`,...scope);
  return {state:'owner_overview',commercial:false,customers:{items:rows.slice(0,50),next:rows.length>50?rows[49].id:null},recent_audit:audit};
 }
 const q=(sql,...args)=>store.q(sql,...args);
 let batch,action;
 if(route==='customer-create'){
  action='create';
  batch=[q(`INSERT OR IGNORE INTO customers(id,active,channel) SELECT ?,1,'beta' WHERE ${auth}`,v.customer,...scope),
    q("INSERT INTO owner_customer_audit(at,actor,customer_id,action,previous_active,new_active) SELECT ?,?,?,'create',NULL,1 WHERE changes()=1",now,actor.id,v.customer)];
 }else{
  action=v.active?'enable':'suspend';
  batch=[q(`UPDATE customers SET active=? WHERE id=? AND channel='beta' AND active=? AND ${auth}`,Number(v.active),v.customer,Number(v.expected_active),...scope),
    q("INSERT INTO owner_customer_audit(at,actor,customer_id,action,previous_active,new_active) SELECT ?,?,?,?,?,? WHERE changes()=1",now,actor.id,v.customer,action,Number(v.expected_active),Number(v.active))];
 }
 const rows=await store.db.batch(batch);
 if(Number(rows[0]?.meta?.changes??rows[0]?.changes)!==1||Number(rows[1]?.meta?.changes??rows[1]?.changes)!==1)return null;
 return {state:'customer_'+({create:'created',suspend:'suspended',enable:'enabled'})[action],customer:v.customer,commercial:false,local_pos_unchanged:true};
}
