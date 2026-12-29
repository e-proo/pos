// Isolated publisher workstation adapter: no HTTP handler, no deployment,
// no access to private keys. SQL/R2 bindings and PHP verifier are trusted
// local administrative configuration, never supplied by a retailer.
import { execFile } from 'node:child_process';
import {createPublicKey} from 'node:crypto';
import { promisify } from 'node:util';
import { mkdtemp, mkdir, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { sha256,keyFor,random,SqlStore } from './core.mjs';
import {verifyStagingBindings} from './provider-staging.mjs';
const STAGING_AUTHORITY=Symbol('provider-staging-authority');
const PILOT_AUTHORITY=Symbol('private-pilot-authority');
const exec=promisify(execFile), verifier=fileURLToPath(new URL('../tools/deployment/pos-verify-publication.php',import.meta.url));
const hex=/^[a-f0-9]{64}$/, id=/^[a-zA-Z0-9_-]{1,100}$/;
const check=(v,m='publisher operation denied')=>{if(!v)throw Error(m);};
const asBytes=v=>{check(v instanceof Uint8Array&&v.length>0&&v.length<=1073741824,'invalid publication bytes');return Buffer.from(v);};
const changes=r=>Number(r.meta?.changes??r.changes);
const publicPin=async value=>{
  const text=asBytes(value).toString('utf8');check(text.length<=8192&&text.startsWith('-----BEGIN PUBLIC KEY-----'),'public review key required');
  const key=createPublicKey(text),pem=key.export({type:'spki',format:'pem'});
  check(key.asymmetricKeyType==='rsa'&&[3072,4096].includes(key.asymmetricKeyDetails?.modulusLength)&&text.replace(/\r\n?/g,'\n').trim()===pem.trim(),'canonical RSA review key required');
  return sha256(pem);
};
// Root metadata is inspected ONLY to prove no key identity is shared across
// the two pinned domains or their independent reviewer/owner. PHP performs
// the actual threshold/signature/expiry verification for every bundle.
async function rootKeyPins(root,domain){
  const envelope=JSON.parse(asBytes(root).toString('utf8'));
  check(typeof envelope.payload==='string'&&envelope.payload.length<=1024*1024,'invalid pinned root');
  const bytes=Buffer.from(envelope.payload,'base64');check(bytes.toString('base64')===envelope.payload,'root payload not canonical');
  const md=JSON.parse(bytes.toString('utf8'));
  check(md.kind==='root'&&md.domain===domain&&Array.isArray(md.keys)&&md.keys.length>0&&md.keys.length<=32,'wrong root domain or inventory');
  const pins=await Promise.all(md.keys.map(async k=>{check(k&&typeof k.pem==='string'&&await publicPin(Buffer.from(k.pem))===k.id,'root public key differs');return k.id;}));
  check(new Set(pins).size===pins.length,'duplicate root public key');return pins;
}
export class PublisherAuthority {
  #staging=false;#pilot=false;#identity=null;#pilotMetadata=null;#closed=false;
  static async openProviderStaging({provider,php='php',reviewPem,ownerPem,betaRoot,stableRoot,now=()=>Math.floor(Date.now()/1000)}) {
    check(provider?.mode==='provider-staging'&&await sha256(asBytes(betaRoot))===provider.betaRootPin,'independent staging Beta root required');
    const [{ProviderStagingR2},{ProviderStagingD1}]=await Promise.all([import('./provider-r2-admin.mjs'),import('./provider-d1-admin.mjs')]);
    const bucket=await ProviderStagingR2.open(provider);
    try{
      const db=await ProviderStagingD1.open({...provider,bucket}),store=new SqlStore(db);
      const policy=await store.one('SELECT * FROM publisher_policy WHERE id=1');
      check(policy&&policy.review_pin===await publicPin(reviewPem)&&policy.owner_pin===await publicPin(ownerPem)&&policy.beta_root_pin===provider.betaRootPin&&policy.stable_root_pin===await sha256(asBytes(stableRoot)),'independent staging authority pins differ');
      const authority=new PublisherAuthority({store,bucket,php,reviewPem,ownerPem,betaRoot,stableRoot,now,mode:'provider-staging'},STAGING_AUTHORITY);
      authority.#identity=Object.freeze({db,bucket,stageId:provider.stageId,origin:provider.origin,betaRootPin:provider.betaRootPin});
      return authority;
    }catch{bucket.close();throw Error('staging authority not confirmed');}
  }
  static async openProviderPrivatePilot({provider,php='php',reviewPem,ownerPem,betaRoot,stableRoot,now=()=>Math.floor(Date.now()/1000)}){
    check(provider?.mode==='supervised-private-pilot','dedicated private pilot authority required');
    const {pilotId,origin,stableRootPin,deliveryPin,customerRef,account,betaRootPin,reviewPin,ownerPin}=provider;
    const input={pilotId,origin,stableRootPin,deliveryPin,customerRef,account,betaRootPin,reviewPin,ownerPin};
    const {privatePilotIdentity}=await import('./provider-private-pilot.mjs');
    const metadata=privatePilotIdentity(input);
    check(await sha256(asBytes(betaRoot))===betaRootPin&&await sha256(asBytes(stableRoot))===stableRootPin&&await publicPin(reviewPem)===reviewPin&&await publicPin(ownerPem)===ownerPin,'private pilot authority pins differ');
    const keys=[reviewPin,ownerPin,...await rootKeyPins(betaRoot,'beta'),...await rootKeyPins(stableRoot,'stable')];
    check(new Set(keys).size===keys.length,'Beta, Stable, reviewer and owner key identities must be independent');
    const [{ProviderPrivatePilotR2},{ProviderPrivatePilotD1}]=await Promise.all([import('./provider-r2-admin.mjs'),import('./provider-d1-admin.mjs')]);
    const bucket=await ProviderPrivatePilotR2.open(provider);
    try{
      const db=await ProviderPrivatePilotD1.open({...provider,bucket}),store=new SqlStore(db);
      const authority=new PublisherAuthority({store,bucket,php,reviewPem,ownerPem,betaRoot,stableRoot,now,mode:'supervised-private-pilot'},PILOT_AUTHORITY);
      authority.#identity=Object.freeze({db,bucket,...input});authority.#pilotMetadata=Object.freeze(metadata);
      return authority;
    }catch{bucket.close();throw Error('private pilot authority not confirmed');}
  }
  constructor({store,bucket,php='php',reviewPem,ownerPem,betaRoot,stableRoot,now=()=>Math.floor(Date.now()/1000),mode},brand) {
    check(mode==='isolated-test'||(mode==='provider-staging'&&brand===STAGING_AUTHORITY)||(mode==='supervised-private-pilot'&&brand===PILOT_AUTHORITY),'publisher disabled outside reviewed provider modes or isolated TEST');
    this.#staging=mode==='provider-staging';this.#pilot=mode==='supervised-private-pilot';
    this.store=store;this.bucket=bucket;this.php=php;this.now=now;
    this.reviewPem=asBytes(reviewPem);this.ownerPem=asBytes(ownerPem);
    this.roots={beta:asBytes(betaRoot),stable:asBytes(stableRoot)};
  }
  close(){if(this.#staging||this.#pilot){this.#closed=true;this.bucket.close();}}
  async account(token,role,channel) {
    if(this.#staging){check(!this.#closed&&this.#identity,'staging authority closed');await verifyStagingBindings(this.#identity);}
    if(this.#pilot){check(!this.#closed&&this.#identity,'private pilot authority closed');await (await import('./provider-private-pilot.mjs')).verifyPrivatePilotBindings(this.#identity);}
    check(typeof token==='string'&&hex.test(token));
    const hash=await sha256(token),a=await this.store.one('SELECT id,credential_hash FROM publisher_accounts WHERE credential_hash=? AND role=? AND active=1 AND expires>?',hash,role,this.now());
    check(a&&(!this.#staging||a.id.startsWith('stg-')));
    if(this.#pilot){
      const m=/^pilot-(beta|stable)-(builder|approver|publisher)-[a-z0-9_-]{1,40}$/.exec(a.id);
      check(m&&m[2]===role&&(!channel||m[1]===channel),'channel-specific publisher role required');
      return {...a,channel:m[1]};
    }
    return a;
  }
  async #requirePilotRelease(actor,release){
    if(this.#pilot){
      const r=await this.store.one("SELECT channel FROM releases WHERE id=? AND visibility='private'",release);
      check(r?.channel===actor.channel,'publisher release outside channel');
    }
  }
  // Read-only exact lookup for uncertain provider responses. No listing,
  // customer IDs or credentials are returned. A caller must hold its
  // independent staging role, and both pinned resources are reattested.
  async inspect(token,role,kind,value,expectedChannel) {
    check((this.#staging||this.#pilot)&&typeof value==='string'&&['builder','approver','publisher'].includes(role)&&((kind==='release'&&id.test(value))||(kind==='catalog'&&hex.test(value))),'staging inspection requires exact release/catalog and role');
    const actor=await this.account(token,role,expectedChannel),channel=this.#pilot?actor.channel:'beta';
    const match=kind==='release'?'r.id=?':'r.catalog_sha=?';
    const rows=await this.store.all(`SELECT r.id AS release,r.version,r.state,r.record_digest AS digest,r.catalog_sha,r.expires,
      CASE WHEN r.state='published' AND EXISTS(SELECT 1 FROM channel_heads h WHERE h.release_id=r.id AND h.channel=r.channel AND h.visibility='private') THEN 1 ELSE 0 END AS current_head, s.record_digest AS seal
      FROM releases r LEFT JOIN release_seals s ON s.release_id=r.id
      WHERE r.channel=? AND r.visibility='private' AND ${match}`,channel,value);
    check(rows.length<=1,'ambiguous staging release; inspect provider transaction');
    if(!rows.length)return {state:'not_found',commercial:false};
    const r=rows[0];
    check(r.seal===r.digest&&id.test(r.release)&&hex.test(r.digest)&&hex.test(r.catalog_sha)&&Number.isSafeInteger(r.version)&&Number.isSafeInteger(r.expires)&&['draft','approved','published','withdrawn'].includes(r.state),'invalid staging release identity');
    return {release:r.release,version:r.version,state:r.state,digest:r.digest,catalog_sha:r.catalog_sha,expires:r.expires,current_head:Number(r.current_head)===1,expired:r.expires<=this.now(),commercial:false};
  }
  async put(bytes) {
    const sha=await sha256(bytes),key=keyFor(sha);
    await this.bucket.put(key,bytes,{sha256:sha,onlyIf:{etagDoesNotMatch:'*'}});
    const head=await this.bucket.head(key),actual=head?.checksums?.sha256;
    check(head?.size===bytes.length&&actual&&Buffer.from(actual).toString('hex')===sha,'immutable object checksum mismatch');
    await this.store.run('INSERT INTO blobs(sha,bytes) VALUES(?,?) ON CONFLICT DO NOTHING',sha,bytes.length);
    check((await this.store.one('SELECT bytes FROM blobs WHERE sha=?',sha))?.bytes===bytes.length,'blob identity mismatch');
    return {sha,bytes:bytes.length};
  }
  async verify(channel,bundle,t,count=1) {
    const policy=await this.store.one('SELECT * FROM publisher_policy WHERE id=1');
    check(policy&&['beta','stable'].includes(channel),'missing pinned authority');
    const rootPin=policy[channel+'_root_pin'];
    check(await sha256(this.roots[channel])===rootPin,'root differs from independent pin');
    const roleFlags={runtime:bundle.runtimeAcceptance!==undefined,manager:bundle.managerAcceptance!==undefined,application:bundle.buildEvidence!==undefined||bundle.sbom!==undefined};
    check(Object.values(roleFlags).filter(Boolean).length===1&&(!roleFlags.application||(bundle.buildEvidence!==undefined&&bundle.sbom!==undefined)),'ambiguous reviewed package artifact');
    const role=Object.keys(roleFlags).find(k=>roleFlags[k]);
    const files={ci:asBytes(bundle.ci),decision:asBytes(bundle.decision),artifact:asBytes(bundle.artifact),catalog:asBytes(bundle.catalog),package:asBytes(bundle.package),
      'release.zip':asBytes(bundle.archive),'manifest.json':asBytes(bundle.manifest),...(role==='runtime'?{'runtime-acceptance.json':asBytes(bundle.runtimeAcceptance)}:role==='manager'?{'manager-acceptance.json':asBytes(bundle.managerAcceptance)}:{'build-evidence.json':asBytes(bundle.buildEvidence),'sbom.cdx.json':asBytes(bundle.sbom)})};
    if(bundle.beta!==undefined&&bundle.beta!==null)files.beta=asBytes(bundle.beta);
    if(bundle.extension!==undefined){files.extension=asBytes(bundle.extension);files.priorCatalog=asBytes(bundle.priorCatalog);}
    const dir=await mkdtemp(join(tmpdir(),'pos-publisher-'));
    try {
      const build=join(dir,'build');await mkdir(build,{mode:0o700});
      for(const [name,bytes] of Object.entries(files))await writeFile(join(name.includes('.')?build:dir,name),bytes,{flag:'wx',mode:0o600});
      const write=async(name,bytes)=>{const p=join(dir,name);await writeFile(p,bytes,{flag:'wx',mode:0o600});return p;};
      const [reviewPem,ownerPem,root]=await Promise.all([write('review.pem',this.reviewPem),write('owner.pem',this.ownerPem),write('root.json',this.roots[channel])]);
      let result;
      try { const r=await exec(this.php,[verifier,join(dir,'ci'),join(dir,'decision'),files.beta?join(dir,'beta'):'-',reviewPem,policy.review_pin,ownerPem,policy.owner_pin,join(dir,'artifact'),build,root,rootPin,join(dir,'catalog'),join(dir,'package'),String(t),files.extension?join(dir,'extension'):'-',files.extension?join(dir,'priorCatalog'):'-',String(count),String(bundle.priorCount??1)],{timeout:120000,maxBuffer:2*1024*1024});result=JSON.parse(r.stdout); }
      catch {throw Error('pinned review, catalog or package verification rejected');}
      const p=result.package;
      check(p.package_type===role&&p.domain===channel&&p.archive_sha256===await sha256(files['release.zip'])&&p.file_manifest_sha256===await sha256(files['manifest.json'])&&result.decision_sha256===await sha256(files.decision)&&result.ci_sha256===await sha256(files.ci)&&result.catalog_sha256===await sha256(files.catalog)&&result.envelope_sha256===await sha256(files.package),'verified bytes changed');
      return {result,files};
    } finally {await rm(dir,{recursive:true,force:true});}
  }
  async draft(token,channel,bundle) {
    check(!this.#staging||channel==='beta','staging private Beta only');
    const actor=await this.account(token,'builder',channel),t=this.now();
    // Every byte of every entry is independently reviewed. A signed catalog
    // alone is never sufficient to add an extra package to distribution.
    const bundles=bundle.entries??[bundle];
    check(Array.isArray(bundles)&&bundles.length>=1&&bundles.length<=16,'invalid aggregate catalog inventory');
    const catalog=asBytes(bundle.catalog), catalogSha=await sha256(catalog);
    const verified=[];
    for(const entry of bundles){
      const r=await this.verify(channel,{...entry,catalog},t,bundles.length);
      verified.push(r);
    }
    const first=verified[0].result, signed=first.catalog, scope=first.rollout;
    const scopeKey=x=>JSON.stringify([x.mode,[...x.customers].sort()]);
    const visibility=first.package.visibility;
    check(!this.#staging||(visibility==='private'&&scope.customers.every(id=>id.startsWith('stg-'))),'staging private synthetic scope required');
    if(this.#pilot){
      const i=this.#pilotMetadata,expected=channel==='beta'?i.beta_customer_ref:i.customer_ref;
      check(['beta','stable'].includes(channel)&&visibility==='private'&&scope.mode==='pilot'&&scope.customers.length===1&&scope.customers[0]===expected&&verified.every(v=>!v.files.extension),'exact private channel pilot scope required');
    }
    check(signed.packages.length===verified.length,'incomplete aggregate catalog');
    for(let i=0;i<verified.length;i++){
      const v=verified[i].result,p=v.package,e=signed.packages[i];
      check(v.catalog_sha256===catalogSha&&v.catalog.version===signed.version&&p.visibility===visibility&&scopeKey(v.rollout)===scopeKey(scope),'mixed catalog scope or visibility');
      check(e.package_type===p.package_type&&e.sequence===p.sequence&&e.release_id===p.release_id&&e.envelope_sha256===v.envelope_sha256,'missing, duplicate or misordered reviewed entry');
    }
    const betaMatches=[];
    if(channel==='stable'){
      for(const {result:v,files} of verified){
        const p=v.package;
        check(v.beta&&files.beta&&v.beta_sha256===await sha256(files.beta),'missing Beta acceptance');
        const extra=this.#pilot?" AND r.expires>? AND a.scope='pilot' AND EXISTS(SELECT 1 FROM release_pilot pp WHERE pp.release_id=r.id AND pp.customer_id=?)":"";
        const params=[p.package_type,p.release_id,p.sequence,await sha256(files['release.zip']),await sha256(files['manifest.json']),await sha256(files.ci),await sha256(files.artifact),v.beta.accepted_at];
        if(this.#pilot)params.push(t,this.#pilotMetadata.beta_customer_ref);
        const match=await this.store.one(`SELECT a.release_id FROM release_authority a JOIN releases r ON r.id=a.release_id JOIN channel_heads h ON h.release_id=r.id
          WHERE r.channel='beta' AND r.visibility='private' AND r.state='published' AND a.package_type=? AND a.package_release_id=? AND a.package_sequence=? AND a.archive_sha=? AND a.manifest_sha=? AND a.ci_sha=? AND a.artifact_sha=? AND EXISTS(SELECT 1 FROM audit l WHERE l.release_id=a.release_id AND l.kind='authority_publish' AND l.at<=?)${extra} ORDER BY r.version DESC LIMIT 1`,...params);
        check(match,'exact Beta build has not been published');betaMatches.push(match.release_id);
      }
    }
    const release=random(),entries=[], catalogObject=await this.put(catalog);
    let expires=signed.expires_at;
    for(let i=0;i<verified.length;i++){
      const {result:v,files}=verified[i],p=v.package,storage={};
      expires=Math.min(expires,p.expires_at);
      for(const [name,bytes] of Object.entries(files))storage[name]=name==='catalog'?catalogObject:await this.put(bytes);
      const beta=betaMatches[i]??null;let parent=null;
      if(files.extension){
        check(v.scope_expansion_sha256===storage.extension.sha&&v.prior_catalog_sha256===storage.priorCatalog.sha,'expansion proof differs');
        const prior=await this.store.one(`SELECT a.release_id FROM release_authority a JOIN releases r ON r.id=a.release_id JOIN channel_heads h ON h.release_id=r.id WHERE r.channel=? AND r.visibility=? AND r.state='published' AND a.scope='pilot' AND a.package_type=? AND a.package_sequence=? AND a.decision_sha=? AND r.catalog_sha=?`,channel,p.visibility,p.package_type,p.sequence,storage.decision.sha,storage.priorCatalog.sha);
        check(prior,'scope expansion requires current exact pilot');parent=prior.release_id;
      }
      entries.push({i,p,storage,beta,parent,betaAcceptedAt:v.beta?.accepted_at??null});
    }
    const record={release,channel,visibility,version:signed.version,expires,scope,catalog:catalogObject,entries};
    const digest=await sha256(JSON.stringify(record)),s=this.store;
    await s.db.batch([
      s.q(`INSERT INTO releases(id,channel,visibility,version,state,created_by,record_digest,catalog_sha,expires,rollout)
      SELECT ?,?,?,?,'draft',id,?,?,?,10000 FROM publisher_accounts WHERE id=? AND credential_hash=? AND role='builder' AND active=1 AND expires>?`,release,channel,visibility,signed.version,digest,catalogObject.sha,expires,actor.id,actor.credential_hash,this.now()),
      ...entries.map(({i,p,storage,beta,parent,betaAcceptedAt})=>s.q('INSERT INTO release_authority(release_id,entry_index,package_type,package_release_id,package_sequence,archive_sha,manifest_sha,envelope_sha,ci_sha,decision_sha,beta_acceptance_sha,artifact_sha,scope,beta_release,beta_accepted_at,parent_release) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        release,i,p.package_type,p.release_id,p.sequence,storage['release.zip'].sha,storage['manifest.json'].sha,storage.package.sha,storage.ci.sha,storage.extension?.sha??storage.decision.sha,storage.beta?.sha??null,storage.artifact.sha,scope.mode,beta,betaAcceptedAt,parent)),
      ...scope.customers.map(customer=>s.q('INSERT INTO release_pilot(release_id,customer_id) VALUES(?,?)',release,customer)),
      s.q('INSERT INTO release_files(release_id,name,sha) VALUES(?,?,?)',release,'catalog.json',catalogObject.sha),
      ...entries.flatMap(({i,storage})=>[['package.json','package'],['manifest.json','manifest.json'],['zip','release.zip']].map(([name,key])=>s.q('INSERT INTO release_files(release_id,name,sha) VALUES(?,?,?)',release,'p'+i+'.'+name,storage[key].sha))),
      s.q('INSERT INTO release_seals VALUES(?,?)',release,digest),
      s.q('INSERT INTO audit(at,kind,actor,release_id) VALUES(?,?,?,?)',t,'authority_draft',actor.id,release)
    ]);
    return {release,digest};
  }
  async approve(token,release,digest,expectedChannel) {
    check(id.test(release)&&hex.test(digest));const a=await this.account(token,'approver',expectedChannel),t=this.now(),s=this.store;await this.#requirePilotRelease(a,release);
    const [r]=await s.db.batch([s.q(`UPDATE releases SET state='approved',approved_by=?,approved_digest=? WHERE id=? AND state='draft' AND created_by<>? AND record_digest=? AND expires>?
      AND EXISTS(SELECT 1 FROM release_authority WHERE release_id=releases.id) AND EXISTS(SELECT 1 FROM publisher_accounts WHERE id=? AND credential_hash=? AND role='approver' AND active=1 AND expires>?)`,a.id,digest,release,a.id,digest,t,a.id,a.credential_hash,t),
      s.q('INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,? WHERE changes()=1',t,'authority_approve',a.id,release)]);
    check(changes(r)===1,'approval denied');
  }
  async publish(token,release,expectedChannel) {
    check(id.test(release));const a=await this.account(token,'publisher',expectedChannel),t=this.now(),s=this.store;await this.#requirePilotRelease(a,release);
    const files=await s.files(release);
    const entries=await s.all('SELECT entry_index FROM release_authority WHERE release_id=? ORDER BY entry_index',release);
    check(entries.length>=1&&entries.length<=16&&files.length===1+3*entries.length&&entries.every((e,i)=>e.entry_index===i),'incomplete sealed publication');
    for(const f of files){const head=await this.bucket.head(keyFor(f.sha));check(head?.size===f.bytes&&head.checksums?.sha256&&Buffer.from(head.checksums.sha256).toString('hex')===f.sha,'published object unavailable');}
    // Atomic transaction includes head, publication and audit; stale revisions
    // or a withdrawn Beta abort before the new head is visible.
    const [r]=await s.db.batch([
      s.q(`UPDATE releases SET state='published' WHERE id=? AND state='approved' AND expires>? AND created_by<>? AND approved_by<>? AND EXISTS(SELECT 1 FROM release_authority WHERE release_id=releases.id)
      AND EXISTS(SELECT 1 FROM publisher_accounts WHERE id=? AND credential_hash=? AND role='publisher' AND active=1 AND expires>?)
      -- A new independent component must not silently hide a currently
      -- available different package role or reduce its authorized audience.
      -- Deliberate retirement is a separately audited withdrawal.
      AND NOT EXISTS(SELECT 1 FROM channel_heads h JOIN releases old ON old.id=h.release_id JOIN release_authority prev ON prev.release_id=old.id
        WHERE h.channel=releases.channel AND h.visibility=releases.visibility AND old.state='published' AND old.expires>?
        AND (NOT EXISTS(SELECT 1 FROM release_authority next WHERE next.release_id=releases.id AND next.package_type=prev.package_type)
          OR (prev.package_type IN ('runtime','manager') AND NOT EXISTS(SELECT 1 FROM release_authority next WHERE next.release_id=releases.id AND next.package_type=prev.package_type AND next.package_sequence=prev.package_sequence AND next.envelope_sha=prev.envelope_sha))
          OR (prev.scope='all' AND EXISTS(SELECT 1 FROM release_authority next WHERE next.release_id=releases.id AND next.scope='pilot'))))`,release,t,a.id,a.id,a.id,a.credential_hash,t,t),
      s.q(`INSERT INTO channel_heads(channel,visibility,release_id,version) SELECT channel,visibility,id,version FROM releases WHERE id=? AND state='published' AND changes()=1
        ON CONFLICT(channel,visibility) DO UPDATE SET release_id=excluded.release_id,version=excluded.version`,release),
      s.q('INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,? WHERE changes()=1',t,'authority_publish',a.id,release)]);
    check(changes(r)===1,'publish denied');
  }
  async withdraw(token,release,expectedChannel) {
    check(id.test(release));const a=await this.account(token,'publisher',expectedChannel),t=this.now(),s=this.store;await this.#requirePilotRelease(a,release);
    const [r]=await s.db.batch([s.q(`UPDATE releases SET state='withdrawn' WHERE id=? AND state='published' AND EXISTS(SELECT 1 FROM release_authority WHERE release_id=releases.id)
      AND EXISTS(SELECT 1 FROM publisher_accounts WHERE id=? AND credential_hash=? AND role='publisher' AND active=1 AND expires>?)`,release,a.id,a.credential_hash,t),
      s.q('INSERT INTO audit(at,kind,actor,release_id) SELECT ?,?,?,? WHERE changes()=1',t,'authority_withdraw',a.id,release)]);
    check(changes(r)===1,'withdraw denied');
  }
}
