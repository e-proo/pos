import {ownerAuthenticate,ownerAction,validOwnerAction} from './owner-admin.mjs';
import {supportAdminAsset,supportOverview,validOverview} from './support-admin.mjs';
// Gateway transport is separate from POS signing and installation.
// This build accepts only an explicitly isolated TEST binding. Production
// activation and authenticated publisher/enrollment workflows are POS-52/53.
const SHA = /^[a-f0-9]{64}$/;
const ID = /^[a-zA-Z0-9_-]{1,100}$/;
const FILE = /^(catalog\.json|[a-zA-Z0-9_-]{1,100}\.(?:package\.json|manifest\.json|zip))$/;
const CHANNELS = new Set(['beta','stable']);
const VIS = new Set(['private','public']);
const MAX_JSON = 4096;
const GRANT_TTL = 600;
const ENROLL_TTL=900, CREDENTIAL_TTL=90*86400;
export const sha256 = async (v) => [...new Uint8Array(await crypto.subtle.digest('SHA-256', typeof v === 'string' ? new TextEncoder().encode(v) : v))].map(b=>b.toString(16).padStart(2,'0')).join('');
export const random = () => [...crypto.getRandomValues(new Uint8Array(32))].map(b=>b.toString(16).padStart(2,'0')).join('');
export const keyFor = sha => { if(!SHA.test(sha)) throw Error('bad digest'); return 'sha256/'+sha; };
const headers = { 'Cache-Control':'private, no-store', 'X-Content-Type-Options':'nosniff', 'Referrer-Policy':'no-referrer' };
class Problem extends Error { constructor(status, code) { super(code); this.status=status; } }
const fail = (s,c) => { throw new Problem(s,c); };
const reply = (data,status=200,extra={})=>new Response(JSON.stringify(data),{status,headers:{...headers,'Content-Type':'application/json; charset=utf-8',...extra}});
const epoch = ()=>Math.floor(Date.now()/1000);
const bearer = req => {
  const m = /^Bearer ([a-f0-9]{64})$/.exec(req.headers.get('Authorization')??'');
  if(!m) fail(401,'authorization_required');
  return m[1];
};
async function body(req) {
  if(!/^application\/json(?:;\s*charset=utf-8)?$/i.test(req.headers.get('Content-Type')??'')) fail(415,'json_required');
  if(Number(req.headers.get('Content-Length')??0)>MAX_JSON) fail(413,'request_too_large');
  const reader=req.body?.getReader(); if(!reader) fail(400,'invalid_body');
  let size=0; const pieces=[];
  try { for(;;){const {done,value}=await reader.read();if(done) break; size+=value.length;if(size>MAX_JSON){await reader.cancel();fail(413,'request_too_large');}pieces.push(value);} }
  finally { reader.releaseLock(); }
  const bytes=new Uint8Array(size);let i=0;for(const p of pieces){bytes.set(p,i);i+=p.length;}
  try { const v=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(bytes));if(!v||typeof v!=='object'||Array.isArray(v)) throw Error();return v; } catch { fail(400,'invalid_body'); }
}
const fields=(v,keys)=>Object.keys(v).sort().join(',')===keys.sort().join(',');
export function rangeFor(value,size,ifRange,etag) {
  if(!value || (ifRange && ifRange!==etag)) return null;
  const m=/^bytes=(\d{0,15})-(\d{0,15})$/.exec(value);
  if(!m || (!m[1]&&!m[2])) fail(416,'invalid_range');
  let start,end;
  if(!m[1]) { const suffix=Number(m[2]);if(!suffix)fail(416,'invalid_range');start=Math.max(0,size-suffix);end=size-1; }
  else {start=Number(m[1]);end=m[2]?Math.min(Number(m[2]),size-1):size-1;}
  if(start>=size||end<start)fail(416,'invalid_range');
  return {offset:start,length:end-start+1};
}
export class SqlStore {
  constructor(db){this.db=db;}
  q(sql,...args){return this.db.prepare(sql).bind(...args);}
  async one(sql,...args){return this.q(sql,...args).first();}
  async all(sql,...args){return (await this.q(sql,...args).all()).results;}
  async run(sql,...args){return this.q(sql,...args).run();}
  async limit(scope,now,max) {
    const result=await this.one(`INSERT INTO limits(scope,bucket,count) VALUES(?,?,1)
      ON CONFLICT(scope,bucket) DO UPDATE SET count=count+1 WHERE count<?
      RETURNING count`,scope,Math.floor(now/60),max);
    if(!result) fail(429,'rate_limited');
  }
  async device(hash,now=epoch()){return this.one(`SELECT d.id,d.channel,d.customer_id,d.cohort,d.credential_hash,d.expires FROM devices d
    JOIN customers c ON c.id=d.customer_id WHERE d.credential_hash=? AND d.active=1 AND d.expires>? AND c.active=1 AND c.channel=d.channel`,hash,now);}
  async support(hash,now){return this.one('SELECT id,customer_id,credential_hash FROM support_accounts WHERE credential_hash=? AND active=1 AND expires>?',hash,now);}
  async issueActivation(actor,customer,previous,now) {
    const id=random(),code=random(),device=random(),cohort=crypto.getRandomValues(new Uint32Array(1))[0]%10000;
    const [row]=await this.db.batch([this.q(`INSERT INTO activations(id,code_hash,customer_id,device_id,channel,support_id,previous_device,cohort,created,expires)
      SELECT ?,?,c.id,?,c.channel,a.id,?,?,?,? FROM customers c JOIN support_accounts a ON a.id=?
      WHERE c.id=? AND c.active=1 AND a.active=1 AND a.credential_hash=? AND a.expires>? AND (a.customer_id IS NULL OR a.customer_id=c.id)
      AND (? IS NULL OR EXISTS(SELECT 1 FROM devices d WHERE d.id=? AND d.customer_id=c.id
        AND NOT EXISTS(SELECT 1 FROM devices n WHERE n.replaces=d.id)))`,
      id,await sha256(code),device,previous,cohort,now,now+ENROLL_TTL,actor.id,customer,actor.credential_hash,now,previous,previous),this.q('INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,NULL WHERE changes()=1',now,'activation_issued',actor.id)]);
    if(Number(row.meta?.changes??row.changes)!==1)fail(404,'not_available');
    return {code,device,expires:now+ENROLL_TTL};
  }
  async enroll(codeHash,digest,now) {
    const r=await this.one(`INSERT INTO devices(id,customer_id,credential_hash,channel,active,cohort,created,expires,activation_id,replaces)
      SELECT a.device_id,a.customer_id,?,c.channel,1,a.cohort,?,?,a.id,a.previous_device
      FROM activations a JOIN customers c ON c.id=a.customer_id JOIN support_accounts s ON s.id=a.support_id
      WHERE a.code_hash=? AND a.consumed IS NULL AND a.expires>? AND c.active=1 AND c.channel=a.channel AND s.active=1 AND s.expires>?
      AND (s.customer_id IS NULL OR s.customer_id=c.id)
      AND NOT EXISTS(SELECT 1 FROM credential_history WHERE digest=?)
      AND NOT EXISTS(SELECT 1 FROM support_accounts WHERE credential_hash=?)
      AND NOT EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=?)
      AND NOT EXISTS(SELECT 1 FROM activations WHERE code_hash=?)
      AND (a.previous_device IS NULL OR (EXISTS(SELECT 1 FROM devices d WHERE d.id=a.previous_device AND d.customer_id=c.id)
        AND NOT EXISTS(SELECT 1 FROM devices d WHERE d.replaces=a.previous_device)))
      RETURNING id,channel,expires`,digest,now,now+CREDENTIAL_TTL,codeHash,now,now,digest,digest,digest,digest);
    if(!r)fail(401,'activation_unavailable');return r;
  }
  async rotate(device,digest,now) {
    const [r]=await this.db.batch([this.q(`UPDATE devices SET credential_hash=?,expires=? WHERE id=? AND credential_hash=? AND active=1
      AND expires>? AND NOT EXISTS(SELECT 1 FROM credential_history WHERE digest=?)
      AND NOT EXISTS(SELECT 1 FROM support_accounts WHERE credential_hash=?)
      AND NOT EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=?)
      AND NOT EXISTS(SELECT 1 FROM activations WHERE code_hash=?)
      AND EXISTS(SELECT 1 FROM customers c WHERE c.id=devices.customer_id AND c.active=1 AND c.channel=devices.channel)
      `,digest,now+CREDENTIAL_TTL,device.id,device.credential_hash,now,digest,digest,digest,digest),this.q('INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,NULL WHERE changes()=1',now,'credential_rotated',device.id)]);
    if(!(Number(r.meta?.changes??r.changes)>=1))fail(409,'rotation_unavailable');
    return {id:device.id,channel:device.channel,expires:now+CREDENTIAL_TTL};
  }
  async revoke(actor,id,now) {
    const [r]=await this.db.batch([this.q(`UPDATE devices SET active=0 WHERE id=? AND active=1 AND EXISTS
       (SELECT 1 FROM support_accounts a WHERE a.id=? AND a.active=1 AND a.credential_hash=? AND a.expires>?
         AND (a.customer_id IS NULL OR a.customer_id=devices.customer_id))`,id,actor.id,actor.credential_hash,now),this.q('INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,NULL WHERE changes()=1',now,'device_revoked',actor.id)]);
    if(Number(r.meta?.changes??r.changes)!==1)fail(404,'not_available');
  }
  async current(channel,visibility,cohort,now,customer=null){
    return this.one(`SELECT r.* FROM channel_heads h JOIN releases r ON r.id=h.release_id
      WHERE h.channel=? AND h.visibility=? AND r.state='published' AND r.expires>? AND r.rollout>? AND (NOT EXISTS(SELECT 1 FROM release_authority a WHERE a.release_id=r.id AND a.scope='pilot') OR EXISTS(SELECT 1 FROM release_pilot p WHERE p.release_id=r.id AND p.customer_id=?))`,channel,visibility,now,cohort,customer);
  }
  async files(id){return this.all('SELECT f.name,b.sha,b.bytes FROM release_files f JOIN blobs b ON b.sha=f.sha WHERE f.release_id=? ORDER BY name',id);}
  async newGrant(r,name,device,now){
    const id=random(),secret=random(),hash=await sha256(secret);
    const row=await this.one(`INSERT INTO grants(id,secret_hash,release_id,name,device_id,credential_hash,expires)
      SELECT ?,?,r.id,f.name,?,?,min(?,r.expires) FROM releases r JOIN channel_heads h ON h.release_id=r.id
      JOIN release_files f ON f.release_id=r.id
      WHERE r.id=? AND f.name=? AND r.state='published' AND r.expires>? AND
      ((r.visibility='public' AND ? IS NULL AND r.rollout=10000) OR
      (r.visibility='private' AND EXISTS(SELECT 1 FROM devices d JOIN customers c ON c.id=d.customer_id WHERE d.id=? AND d.credential_hash=? AND d.active=1 AND d.expires>? AND c.active=1 AND c.channel=d.channel AND d.channel=r.channel AND d.cohort<r.rollout AND (NOT EXISTS(SELECT 1 FROM release_authority a WHERE a.release_id=r.id AND a.scope='pilot') OR EXISTS(SELECT 1 FROM release_pilot p WHERE p.release_id=r.id AND p.customer_id=d.customer_id)))))
      RETURNING expires`,id,hash,device?.id??null,device?.credential_hash??null,now+GRANT_TTL,r.id,name,now,device?.id??null,device?.id??null,device?.credential_hash??null,now);
    if(!row)fail(404,'not_available');
    return {id,secret,expires:row.expires};
  }
  async grant(id,hash,visibility,now) {
    return this.one(`SELECT b.sha,b.bytes,g.device_id,g.name,g.release_id FROM grants g
      JOIN release_files f ON f.release_id=g.release_id AND f.name=g.name
      JOIN blobs b ON b.sha=f.sha JOIN releases r ON r.id=g.release_id
      JOIN channel_heads h ON h.release_id=r.id
      WHERE g.id=? AND g.secret_hash=? AND g.expires>? AND r.expires>? AND r.state='published' AND r.visibility=?
      AND ((r.visibility='public' AND g.device_id IS NULL AND r.rollout=10000)
      OR (r.visibility='private' AND EXISTS(SELECT 1 FROM devices d JOIN customers c ON c.id=d.customer_id WHERE d.id=g.device_id
       AND d.credential_hash=g.credential_hash AND d.active=1 AND d.expires>? AND c.active=1 AND c.channel=d.channel AND d.channel=r.channel AND d.cohort<r.rollout AND (NOT EXISTS(SELECT 1 FROM release_authority a WHERE a.release_id=r.id AND a.scope='pilot') OR EXISTS(SELECT 1 FROM release_pilot p WHERE p.release_id=r.id AND p.customer_id=d.customer_id)))))`,id,hash,now,now,visibility,now);
  }
  async audit(at,kind,actor,release=null){await this.run('INSERT INTO audit(at,kind,actor,release_id) VALUES(?,?,?,?)',at,kind,actor,release);}
}
// R2 binding is private. The read worker exposes neither object names nor
// put/delete/list. Match actual content checksum and recorded length.
export class R2Objects {
  constructor(bucket){this.bucket=bucket;}
  async get(sha,size,range) {
    const result=await this.bucket.get(keyFor(sha),range?{range}:{});
    if(!result?.body) fail(503,'object_unavailable');
    if(result.size!==size || (range && (result.range?.offset!==range.offset || result.range?.length!==range.length))) { await result.body.cancel(); fail(503,'object_unavailable'); }
    const checksum=result.checksums?.sha256;
    if(!checksum || [...new Uint8Array(checksum)].map(b=>b.toString(16).padStart(2,'0')).join('')!==sha) {
      await result.body.cancel(); fail(503,'object_unavailable');
    }
    return result.body;
  }
}
// Source ingress is an external trusted proxy in eventual deployment;
// TEST runs only on configured HTTPS origin, never trusts URL forwarded headers.
export function createGateway({store,objects,origin,now=epoch,remoteIdentity,adminUI=false,ownerUI=false}) {
  if(!/^https:\/\/[a-zA-Z0-9.-]+(?::\d+)?$/.test(origin)) throw Error('HTTPS origin required');
  return async req=>{
    try {
      const u=new URL(req.url);
      if(u.origin!==origin || u.search || u.hash || /%|\\/.test(u.pathname))fail(404,'not_found');
      if(adminUI===true&&['/admin','/admin/app.js','/admin/style.css'].includes(u.pathname)){
        if(req.method!=='GET')fail(405,'method_not_allowed');
        return supportAdminAsset(u.pathname,ownerUI);
      }

      const ownerRoute=/^\/v1\/owner\/(overview|customer-create|customer-status)$/.exec(u.pathname);
      if(ownerRoute){
        if(adminUI!==true||ownerUI!==true||req.method!=='POST')fail(404,'not_found');
        if(req.headers.has('Origin')&&req.headers.get('Origin')!==origin||req.headers.get('Sec-Fetch-Site')==='cross-site')fail(403,'origin_denied');
        const t=now(),network=remoteIdentity(req);
        if(typeof network!=='string'||network.length<1||network.length>128)fail(503,'gateway_unavailable');
        await store.limit('network:'+await sha256(network),t,120);
        const actor=await ownerAuthenticate(store,await sha256(bearer(req)),t);if(!actor)fail(401,'authorization_required');
        await store.limit('owner:'+actor.id,t,20);
        const v=await body(req),route=ownerRoute[1];if(!validOwnerAction(route,v))fail(400,'invalid_body');
        const result=await ownerAction(store,actor,route,v,t);if(!result)fail(409,'not_available');return reply(result,route==='customer-create'?201:200);
      }
      const m=/^\/v1\/(private|public|support)\/(check|grants|enroll|rotate|activation|revoke|overview|download\/([a-f0-9]{64}))$/.exec(u.pathname);
      if(!m)fail(404,'not_found');
      const [,visibility,route,id]=m, t=now();
      const network=remoteIdentity(req);
      if(typeof network!=='string'||network.length<1||network.length>128)fail(503,'gateway_unavailable');
      const netHash=await sha256(network);
      await store.limit('network:'+netHash,t,120);
      if(visibility==='support'){
        if(req.method!=='POST'||!['activation','revoke','overview'].includes(route)||(route==='overview'&&adminUI!==true))fail(404,'not_found');
        if(req.headers.has('Origin')&&req.headers.get('Origin')!==origin)fail(403,'origin_denied');
        if(req.headers.get('Sec-Fetch-Site')==='cross-site')fail(403,'origin_denied');
        const actor=await store.support(await sha256(bearer(req)),t);if(!actor)fail(401,'authorization_required');
        await store.limit('support:'+actor.id,t,20);
        const v=await body(req);
        if(route==='overview'){
          if(!validOverview(v))fail(400,'invalid_body');
          const overview=await supportOverview(store,actor,v,t);if(!overview)fail(404,'not_available');return reply(overview);
        }
        if(route==='activation'){
          if(!fields(v,['customer','replace'])||typeof v.customer!=='string'||!ID.test(v.customer)||!(v.replace===null||(typeof v.replace==='string'&&ID.test(v.replace))))fail(400,'invalid_body');
          return reply(await store.issueActivation(actor,v.customer,v.replace,t),201);
        }
        if(!fields(v,['device'])||typeof v.device!=='string'||!ID.test(v.device))fail(400,'invalid_body');
        await store.revoke(actor,v.device,t);return reply({state:'revoked'});
      }
      if(route==='enroll'){
        if(visibility!=='private'||req.method!=='POST'||req.headers.has('Authorization'))fail(404,'not_found');
        await store.limit('enroll:'+netHash,t,10);
        const v=await body(req);
        if(!fields(v,['code','credential_sha256'])||typeof v.code!=='string'||typeof v.credential_sha256!=='string'||!SHA.test(v.code)||!SHA.test(v.credential_sha256))fail(400,'invalid_body');
        const d=await store.enroll(await sha256(v.code),v.credential_sha256,t);return reply({state:'enrolled',device:d.id,channel:d.channel,expires:d.expires},201);
      }
      if(!id&&!['check','grants','rotate'].includes(route))fail(404,'not_found');
      if(id) {
        if(req.method!=='GET')fail(405,'method_not_allowed');
        const grant=await store.grant(id,await sha256(bearer(req)),visibility,t);
        if(!grant)fail(404,'not_available');
        await store.limit('download:'+ (grant.device_id??await sha256(network)),t,100);
        const etag='"sha256-'+grant.sha+'"';
        let range;try{range=rangeFor(req.headers.get('Range'),grant.bytes,req.headers.get('If-Range'),etag);}catch(e){
          if(e.status===416)return reply({error:'invalid_range'},416,{'Content-Range':'bytes */'+grant.bytes,'Accept-Ranges':'bytes','ETag':etag});throw e;
        }
        // Audit before opening stream; no grant ID, network address or token.
        await store.audit(t,'download',grant.device_id??'public',grant.release_id);
        const stream=await objects.get(grant.sha,grant.bytes,range);
        const h={...headers,'Content-Type':'application/octet-stream','Content-Length':String(range?.length??grant.bytes),'Accept-Ranges':'bytes','ETag':etag};
        if(range)h['Content-Range']=`bytes ${range.offset}-${range.offset+range.length-1}/${grant.bytes}`;
        return new Response(stream,{status:range?206:200,headers:h});
      }
      if(req.method!=='POST')fail(405,'method_not_allowed');
      let device=null,v,channel;
      if(visibility==='private'){
        device=await store.device(await sha256(bearer(req)),t);
        if(!device)fail(401,'authorization_required');
        await store.limit('device:'+device.id,t,60);
      }else if(req.headers.has('Authorization'))fail(400,'public_credentials_forbidden');
      v=await body(req);
      if(route==='rotate'){
        if(!device||!fields(v,['credential_sha256'])||typeof v.credential_sha256!=='string'||!SHA.test(v.credential_sha256))fail(400,'invalid_body');
        const d=await store.rotate(device,v.credential_sha256,t);return reply({state:'rotated',device:d.id,channel:d.channel,expires:d.expires});
      }
      if(route==='check'){
        if(!fields(v,visibility==='private'?[]:['channel']))fail(400,'invalid_body');
      }else if(!fields(v,visibility==='private'?['release','name']:['channel','release','name']) || typeof v.release!=='string'||typeof v.name!=='string'||!ID.test(v.release)||!FILE.test(v.name))fail(400,'invalid_body');
      channel=device?.channel??v.channel;
      if(!CHANNELS.has(channel)||(visibility==='public'&&channel!=='stable'))fail(400,'invalid_channel');
      const r=await store.current(channel,visibility,device?.cohort??9999,t,device?.customer_id??null);
      if(route==='check') {
        if(!r)return reply({state:'no_eligible_release',...(device?{device:device.id,credential_expires:device.expires}:{})});
        const files=await store.files(r.id);
        return reply({state:'available',channel,visibility,release:r.id,version:r.version,expires:r.expires,files,...(device?{device:device.id,credential_expires:device.expires}:{})});
      }
      if(!r||r.id!==v.release)fail(404,'not_available');
      const file=(await store.files(r.id)).find(f=>f.name===v.name);
      if(!file)fail(404,'not_available');
      const grant=await store.newGrant(r,v.name,device,t);
      await store.audit(t,'grant',device?.id??'public',r.id);
      return reply({url:origin+'/v1/'+visibility+'/download/'+grant.id,authorization:'Bearer '+grant.secret,expires:grant.expires,sha256:file.sha,bytes:file.bytes},201);
    } catch(e) { return e instanceof Problem?reply({error:e.message},e.status,e.status===429?{'Retry-After':'60'}:{}):reply({error:'gateway_unavailable'},503); }
  };
}
export default { async fetch(req,env) {
  if(env.POS_GATEWAY_MODE!=='isolated-test' || !env.DB || !env.PACKAGES || !env.POS_GATEWAY_ORIGIN)
    return reply({error:'gateway_disabled'},503);
  // D1 primary binding: do not use stale read-replica sessions for revocation.
  return createGateway({store:new SqlStore(env.DB),objects:new R2Objects(env.PACKAGES),origin:env.POS_GATEWAY_ORIGIN,
    remoteIdentity:r=>r.headers.get('CF-Connecting-IP')??'local-test'})(req);
}};
