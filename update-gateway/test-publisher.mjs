// Isolated fixture publisher only. Not routed by the HTTP worker.
// Production auth, exact build approval and root ceremony belong to POS-53.
import {sha256,keyFor,random} from './core.mjs';
const SHA=/^[a-f0-9]{64}$/;
const ID=/^[a-zA-Z0-9_-]{1,100}$/;
const order=name=>name==='catalog.json'?-1:Number(name.match(/^p(\d+)\./)?.[1])*3+({'package.json':0,'manifest.json':1,zip:2}[name.replace(/^p\d+\./,'')]??99);
const insist=(ok,msg='invalid fixture')=>{if(!ok)throw Error(msg);};
export class TestPublisher {
  constructor(store,bucket,verifyEnvelope,mode){
    insist(mode==='isolated-test','fixture publisher disabled');
    this.store=store;this.bucket=bucket;this.verifyEnvelope=verifyEnvelope;
  }
  async put(bytes) {
    insist(bytes instanceof Uint8Array && bytes.length>0 && bytes.length<=1073741824);
    const sha=await sha256(bytes),key=keyFor(sha);
    // Verify provider checksum, including when a concurrent uploader already
    // created the object. Never overwrite and never accept a caller's key.
    await this.bucket.put(key,bytes,{sha256:sha,onlyIf:{etagDoesNotMatch:'*'}});
    const o=await this.bucket.head(key);
    insist(o&&o.size===bytes.length&&o.checksums?.sha256&&
      [...new Uint8Array(o.checksums.sha256)].map(b=>b.toString(16).padStart(2,'0')).join('')===sha,'object corrupt');
    await this.store.run('INSERT INTO blobs(sha,bytes) VALUES(?,?) ON CONFLICT DO NOTHING',sha,bytes.length);
    const b=await this.store.one('SELECT bytes FROM blobs WHERE sha=?',sha);
    insist(b?.bytes===bytes.length,'blob collision');
    return {sha,bytes:bytes.length};
  }
  async device({id,customer,channel,cohort=0,actor,now=Math.floor(Date.now()/1000)}) {
    insist(actor?.role==='support'&&ID.test(actor.id)&&ID.test(id)&&ID.test(customer)&&['beta','stable'].includes(channel)&&Number.isInteger(cohort)&&cohort>=0&&cohort<10000);
    const secret=random();
    await this.store.db.batch([this.store.q('INSERT INTO customers(id,active,channel) VALUES(?,1,?) ON CONFLICT DO NOTHING',customer,channel),this.store.q('INSERT INTO devices(id,customer_id,channel,cohort,active,credential_hash,created,expires) VALUES(?,?,?,?,1,?,?,?)',id,customer,channel,cohort,await sha256(secret),now,now+90*86400),this.store.q('INSERT INTO audit(at,kind,actor,release_id) VALUES(?,?,?,NULL)',now,'device_created',actor.id)]);
    return secret;
  }
  async revokeDevice(id,actor,now) {
    insist(actor?.role==='support'&&ID.test(actor.id)&&ID.test(id));
    await this.store.db.batch([this.store.q('UPDATE devices SET active=0 WHERE id=?',id),this.store.q('INSERT INTO audit(at,kind,actor,release_id) VALUES(?,?,?,NULL)',now,'revoke_device',actor.id)]);
  }
  // Draft is a complete signed catalog plus exact referenced packages.
  // No file outside the catalog, no mixing visibility/domain, no unknown package.
  async draft({id,channel,visibility,rollout,catalog,packages,actor,now}){
    insist(actor?.role==='builder'&&ID.test(actor.id)&&ID.test(id)&&['beta','stable'].includes(channel)&&['private','public'].includes(visibility));
    insist(Number.isInteger(rollout)&&rollout>=0&&rollout<=10000&&(visibility!=='public'||(rollout===10000&&channel==='stable')));
    const cat=await this.verifyEnvelope(catalog,'catalog',channel,now);
    insist(cat.domain===channel&&cat.kind==='catalog'&&Number.isInteger(cat.version)&&cat.version>0&&cat.expires_at>now&&cat.expires_at<=now+7*86400);
    insist(Array.isArray(cat.packages)&&cat.packages.length>=1&&cat.packages.length<=16&&cat.packages.length===packages.length);
    const describe=async bytes=>{insist(bytes instanceof Uint8Array && bytes.length>0 && bytes.length<=1073741824);return {sha:await sha256(bytes),bytes:bytes.length};};
    const files=[{name:'catalog.json',...await describe(catalog)}], uploads=[catalog];const seen=new Set();let expires=cat.expires_at;
    for(let i=0;i<packages.length;i++){
      const p=packages[i],ent=cat.packages[i];
      const metadata=await this.verifyEnvelope(p.envelope,'package',channel,now);
      const [env,manifest,archive]=await Promise.all([describe(p.envelope),describe(p.manifest),describe(p.archive)]);
      insist(ent.visibility===visibility&&metadata.visibility===visibility&&metadata.domain===channel&&metadata.kind==='package');
      insist(ent.release_id===metadata.release_id&&ent.package_type===metadata.package_type&&ent.sequence===metadata.sequence&&
        ent.envelope_sha256===env.sha&&metadata.file_manifest_sha256===manifest.sha&&ent.archive_sha256===archive.sha&&metadata.archive_sha256===archive.sha&&
        ent.archive_bytes===archive.bytes&&metadata.archive_bytes===archive.bytes&&metadata.expires_at>now);
      const identity=ent.package_type+':'+ent.sequence;insist(!seen.has(identity));seen.add(identity);
      expires=Math.min(expires,metadata.expires_at);
      files.push({name:'p'+i+'.package.json',...env},{name:'p'+i+'.manifest.json',...manifest},{name:'p'+i+'.zip',...archive});
      uploads.push(p.envelope,p.manifest,p.archive);
    }
    for(let i=0;i<uploads.length;i++){const written=await this.put(uploads[i]);insist(written.sha===files[i].sha&&written.bytes===files[i].bytes,'upload changed');}
    const record={id,channel,visibility,rollout,version:cat.version,expires,files};
    const digest=await sha256(JSON.stringify(record));
    await this.store.db.batch([
      this.store.q("INSERT INTO releases(id,channel,visibility,version,state,created_by,record_digest,catalog_sha,expires,rollout) VALUES(?,?,?,?,'draft',?,?,?,?,?)",id,channel,visibility,cat.version,actor.id,digest,files[0].sha,expires,rollout),
      ...files.map(f=>this.store.q('INSERT INTO release_files(release_id,name,sha) VALUES(?,?,?)',id,f.name,f.sha)),
      this.store.q('INSERT INTO audit(at,kind,actor,release_id) VALUES(?,?,?,?)',now,'draft',actor.id,id)]);
    return digest;
  }
  async approve(id,digest,actor,now){
    insist(actor?.role==='approver'&&ID.test(actor.id)&&ID.test(id)&&SHA.test(digest));
    const d=await this.store.one("SELECT * FROM releases WHERE id=? AND state='draft'",id);
    insist(d,'approval denied');
    const ordered=(await this.store.files(id)).map(({name,sha,bytes})=>({name,sha,bytes}));
    // Original order is catalog, then package/manifest/archive by numeric index.
    ordered.sort((a,b)=>order(a.name)-order(b.name));
    insist(await sha256(JSON.stringify({id,channel:d.channel,visibility:d.visibility,rollout:d.rollout,version:d.version,expires:d.expires,files:ordered}))===digest,'changed draft');
    const [result]=await this.store.db.batch([
      this.store.q("UPDATE releases SET state='approved',approved_by=?,approved_digest=? WHERE id=? AND state='draft' AND created_by<>? AND record_digest=? AND expires>?",actor.id,digest,id,actor.id,digest,now),
      this.store.q("INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,? WHERE changes()=1",now,'approve',actor.id,id)]);
    insist(Number(result.meta?.changes??result.changes)===1,'approval denied');
  }
  async publish(id,actor,now) {
    insist(actor?.role==='publisher'&&ID.test(actor.id)&&ID.test(id));
    const r=await this.store.one("SELECT * FROM releases WHERE id=? AND state='approved' AND expires>?",id,now);insist(r,'publish denied');
    // D1 batch atomic. Trigger rejects stale versions even across visibility streams.
    await this.store.db.batch([
      this.store.q("UPDATE releases SET state='published' WHERE id=? AND state='approved' AND expires>?",id,now),
      this.store.q("INSERT INTO channel_heads(channel,visibility,release_id,version) VALUES(?,?,?,?) ON CONFLICT(channel,visibility) DO UPDATE SET release_id=excluded.release_id,version=excluded.version",r.channel,r.visibility,id,r.version),
      this.store.q('INSERT INTO audit(at,kind,actor,release_id) VALUES(?,?,?,?)',now,'publish',actor.id,id)]);
  }
  async withdraw(id,actor,now) {
    insist(actor?.role==='publisher'&&ID.test(actor.id)&&ID.test(id));
    const [result]=await this.store.db.batch([
      this.store.q("UPDATE releases SET state='withdrawn' WHERE id=? AND state='published'",id),
      this.store.q("INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,? WHERE changes()=1",now,'withdraw',actor.id,id)]);
    insist(Number(result.meta?.changes??result.changes)===1,'withdraw denied');
  }
  async cleanup(now) { // metadata housekeeping, never touches releases or blobs
    await this.store.db.batch([this.store.q('DELETE FROM grants WHERE expires<=?',now),this.store.q('DELETE FROM limits WHERE bucket<?',Math.floor(now/60)-2)]);
  }
}
