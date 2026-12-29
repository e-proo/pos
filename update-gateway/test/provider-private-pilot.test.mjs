import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp,readFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {fileURLToPath} from 'node:url';
import {Readable} from 'node:stream';
import {LocalD1} from './local-adapter.mjs';
import {Miniflare} from 'miniflare';
import {SqlStore,sha256,random} from '../core.mjs';
import {PublisherAuthority} from '../publisher-authority.mjs';
import enrollment,{stableMarkerKey,stableMarker} from '../provider-stable-enrollment.mjs';
import pilot,{pilotMarker,privatePilotIdentity,verifyPrivatePilotBindings,pilotMarkerKey} from '../provider-private-pilot.mjs';
import {renderPrivatePilotMigrationPlan,renderPrivatePilotRolePlan,parsePrivatePilotAction} from '../provider-private-pilot-cli.mjs';
const exec=promisify(execFile),php=process.env.POS_TEST_PHP??'php';
const readSource=n=>readFile(new URL('../'+n,import.meta.url),'utf8');
const pilotId='d'.repeat(64),account='isolated-lab',customerRef='stable-test';
const config={format:1,mode:'supervised-private-pilot',pilotId,account,origin:'https://pos-stable-enroll-'+pilotId.slice(0,16)+'.'+account+'.workers.dev',customerRef,deliveryPin:'e'.repeat(64),accountId:'a'.repeat(32),databaseId:'12345678-1234-1234-1234-123456789abc',bucketName:'pos-stable-enroll-'+pilotId.slice(0,16)};
test('private pilot plan preserves exact enrollment origin, resource names and separate pins; no automatic deployment',async()=>{
  const cfg={...config,stableRootPin:'1'.repeat(64),betaRootPin:'2'.repeat(64),reviewPin:'3'.repeat(64),ownerPin:'4'.repeat(64)};
  const plan=await renderPrivatePilotMigrationPlan(cfg);
  assert.equal(plan.worker.name,cfg.bucketName);assert.equal(plan.worker.vars.POS_STABLE_ORIGIN,cfg.origin);
  assert.equal(plan.worker.d1_databases[0].database_id,cfg.databaseId);assert.equal(plan.worker.preview_urls,false);
  assert.equal(plan.commercial_approved,false);assert.equal(plan.public_distribution,false);
  assert.equal(plan.statements[2].params[0],'stg-pilot-'+pilotId.slice(0,16));
  for(const patch of [{betaRootPin:cfg.stableRootPin},{ownerPin:cfg.reviewPin},{bucketName:'pos-staging-test'},{origin:'https://other.workers.dev'},{deliveryPin:cfg.pilotId},{customerRef:'stg-other'},{mode:'provider-staging'},{secret:'not allowed'}]){
    await assert.rejects(renderPrivatePilotMigrationPlan({...cfg,...patch}));
  }
  const role={actor:'pilot-stable-builder-fixture',channel:'stable',digest:'5'.repeat(64),expires:1010,role:'builder'};
  assert.equal((await renderPrivatePilotRolePlan(cfg,role,1000)).statement.params[1],'builder');
  await assert.rejects(renderPrivatePilotRolePlan(cfg,{...role,actor:'pilot-beta-builder-fixture'},1000));
  await assert.rejects(renderPrivatePilotRolePlan(cfg,{...role,token:'do not expose'},1000));
  const support=await renderPrivatePilotRolePlan(cfg,{...role,actor:'pilot-support-beta-fixture',channel:'beta',role:'support'},1000);
  assert.equal(support.statement.params[1],'stg-pilot-'+pilotId.slice(0,16));
  assert.throws(()=>parsePrivatePilotAction(['cfg','keys','draft','stable','bundle']));
  assert.throws(()=>parsePrivatePilotAction(['cfg','keys','publish','public','release','--confirm-private-pilot']));
  assert.deepEqual(parsePrivatePilotAction(['cfg','keys','draft','stable','bundle','--confirm-private-pilot']),{config:'cfg',keys:'keys',action:'draft',channel:'stable',params:['bundle']});
});
test('real PHP-pinned private pilot: preserve enrollment, exact dual-channel seats, six separate role credentials, atomic promotion and download',async()=>{
 const db=new LocalD1(),store=new SqlStore(db),dir=await mkdtemp(join(tmpdir(),'pos-private-pilot-'));
 let authority;
 try{
  await exec(php,[fileURLToPath(new URL('../../tools/acceptance/pos-publisher-authority-fixture.php',import.meta.url)),dir,'private-pilot'],{timeout:90000,maxBuffer:2*1024*1024});
  const read=n=>readFile(join(dir,n)),pins=JSON.parse(await read('pins.json')),now=()=>pins.now;
  const v={...config,stableRootPin:pins.stable_root_pin,betaRootPin:pins.beta_root_pin,reviewPin:pins.review_pin,ownerPin:pins.owner_pin};
  const plan=await renderPrivatePilotMigrationPlan(v),i=privatePilotIdentity(v),enrollmentMarker=stableMarker(v);
  // Start from the exact enrollment-only schema and a genuinely registered Stable device.
  db.db.exec(await readSource('provider-stable-enrollment-schema.sql'));
  await store.run('INSERT INTO stable_enrollment_identity VALUES(1,?,?,?,?,?,?)',v.pilotId,v.origin,await sha256(enrollmentMarker),v.stableRootPin,v.deliveryPin,v.customerRef);
  await store.run('INSERT INTO customers VALUES(?,1,?)',v.customerRef,'stable');
  const stableSupport=random(),stableToken=random(),betaSupport=random(),betaToken=random(),rotated=random();
  await store.run('INSERT INTO support_accounts VALUES(?,?,?,1,?)','pilot-support-stable',v.customerRef,await sha256(stableSupport),now()+3600);
  const supportActor=await store.support(await sha256(stableSupport),now());
  const activation=await store.issueActivation(supportActor,v.customerRef,null,now());
  const stableDevice=await store.enroll(await sha256(activation.code),await sha256(stableToken),now());
  const deviceBefore=await store.device(await sha256(stableToken),now());
  const objects=new Map([[stableMarkerKey(),Buffer.from(enrollmentMarker)]]);
  const objectBinding={async get(key,{range}={}){
    const o=objects.get(key);if(!o)return null;
    const bytes=range?o.subarray(range.offset,range.offset+range.length):o;
    return {size:o.length,checksums:{sha256:Uint8Array.from(Buffer.from(await sha256(o),'hex')).buffer},...(range?{range}:{}),body:new ReadableStream({start(c){c.enqueue(bytes);c.close();}}),text:async()=>bytes.toString('utf8')};
  }};
  const env={POS_GATEWAY_MODE:'supervised-private-pilot',STABLE_DB:db,STABLE_PACKAGES:objectBinding,POS_STABLE_ORIGIN:v.origin,POS_STABLE_ID:v.pilotId,POS_STABLE_ROOT_PIN:v.stableRootPin,POS_STABLE_DELIVERY_PIN:v.deliveryPin,POS_STABLE_CUSTOMER_REF:v.customerRef,POS_STABLE_WORKERS_DEV_ACCOUNT:v.account,POS_PILOT_BETA_ROOT_PIN:v.betaRootPin,POS_PILOT_REVIEW_PIN:v.reviewPin,POS_PILOT_OWNER_PIN:v.ownerPin};
  const request=(path,token,body={})=>new Request(v.origin+path,{method:'POST',headers:{'CF-Connecting-IP':'192.0.2.1','Content-Type':'application/json',...(token?{Authorization:'Bearer '+token}:{})},body:JSON.stringify(body)});
  const fetch=(path,token,body)=>pilot.fetch(request(path,token,body),env);
  assert.equal((await fetch('/v1/private/check',stableToken)).status,503); // unmigrated
  // Atomic migration and identity inserts, no trigger gap or customer reset.
  db.db.exec('BEGIN IMMEDIATE');
  try{db.db.exec(await readSource(plan.schema_file));for(const x of plan.statements)db.db.prepare(x.sql).run(...x.params);db.db.exec('COMMIT');}catch(e){db.db.exec('ROLLBACK');throw e;}
  assert.deepEqual(await store.device(await sha256(stableToken),now()),deviceBefore);
  assert.equal((await enrollment.fetch(request('/v1/private/check',stableToken),{...env,POS_GATEWAY_MODE:'supervised-stable-enrollment'})).status,503);
  assert.equal((await fetch('/v1/private/check',stableToken)).status,503); // second marker not present
  objects.set(pilotMarkerKey(),Buffer.from(pilotMarker(v)));
  assert.ok(await verifyPrivatePilotBindings({db,bucket:objectBinding,...v}));
  const check=await fetch('/v1/private/check',stableToken);assert.equal(check.status,200);assert.equal((await check.json()).state,'no_eligible_release');
  assert.equal((await fetch('/v1/public/check',null,{channel:'stable'})).status,404);
  assert.equal((await fetch('/v1/owner/customer-create',stableSupport,{})).status,404);
  assert.equal((await pilot.fetch(request('/v1/private/check',stableToken),{...env,STAGING_DB:db})).status,503);
  assert.equal((await pilot.fetch(request('/v1/private/check',stableToken),{...env,POS_PILOT_BETA_ROOT_PIN:'0'.repeat(64)})).status,503);
  await assert.rejects(store.run('DELETE FROM customers WHERE id=?',v.customerRef));
  await assert.rejects(store.run('INSERT INTO customers VALUES(?,1,?)','other','stable'));
  await assert.rejects(store.run('INSERT INTO support_accounts VALUES(?,?,?,1,?)','pilot-support-global',null,await sha256(random()),now()+3600));
  await assert.rejects(store.run('INSERT INTO publisher_accounts VALUES(?,?,?,1,?)','global-builder','builder',await sha256(random()),now()+3600));
  await assert.rejects(store.issueActivation(supportActor,v.customerRef,null,now()));
  await store.run('INSERT INTO support_accounts VALUES(?,?,?,1,?)','pilot-support-beta',i.beta_customer_ref,await sha256(betaSupport),now()+3600);
  assert.notEqual((await fetch('/v1/support/activation',stableSupport,{customer:i.beta_customer_ref,replace:null})).status,201);
  const ba=await fetch('/v1/support/activation',betaSupport,{customer:i.beta_customer_ref,replace:null});assert.equal(ba.status,201);
  const code=(await ba.json()).code;
  const be=await fetch('/v1/private/enroll',null,{code,credential_sha256:await sha256(betaToken)});assert.equal(be.status,201);
  const betaDevice=await be.json();assert.equal(betaDevice.channel,'beta');
  // Exact mock provider transports execute real SQLite transactions and
  // preserve two markers; no Cloudflare network or customer data.
  let r2Writes=0,d1Requests=0;
  const provider={...v,token:'fake-provider-private-pilot',accessKeyId:'b'.repeat(32),secretAccessKey:'c'.repeat(64)};
  provider.fetchImpl=async(url,opts)=>{
    assert.equal(url,'https://api.cloudflare.com/client/v4/accounts/'+v.accountId+'/d1/database/'+v.databaseId+'/query');assert.equal(opts.redirect,'error');d1Requests++;
    const {batch}=JSON.parse(opts.body);db.db.exec('BEGIN');
    try{
      const result=batch.map(({sql,params})=>{
        const s=db.db.prepare(sql);let results,changes;
        if(s.columns().length){results=s.all(...params);changes=Number(db.db.prepare('SELECT changes() AS n').get().n);}
        else{const r=s.run(...params);results=[];changes=Number(r.changes);}
        return {success:true,results,meta:{changes,served_by_primary:true}};
      });
      db.db.exec('COMMIT');return new Response(JSON.stringify({success:true,errors:[],result}),{headers:{'content-type':'application/json'}});
    }catch{db.db.exec('ROLLBACK');return new Response(JSON.stringify({success:false,errors:[{message:'fixture rejects transaction'}],result:null}),{headers:{'content-type':'application/json'}});}
  };
  provider.clientFactory=cfg=>({destroy(){},async send(cmd){
    assert.equal(cfg.endpoint,'https://'+v.accountId+'.r2.cloudflarestorage.com');const p=cmd.input;assert.equal(p.Bucket,v.bucketName);
    const old=objects.get(p.Key);
    if(cmd.constructor.name==='PutObjectCommand'){
      assert.equal(p.IfNoneMatch,'*');assert.equal(p.ChecksumSHA256,Buffer.from(await sha256(p.Body),'hex').toString('base64'));
      if(old)throw Object.assign(Error('exists'),{$metadata:{httpStatusCode:412}});
      r2Writes++;objects.set(p.Key,Buffer.from(p.Body));return {$metadata:{httpStatusCode:200}};
    }
    if(!old)throw Object.assign(Error('missing'),{$metadata:{httpStatusCode:404}});
    const info={ContentLength:old.length,ChecksumSHA256:Buffer.from(await sha256(old),'hex').toString('base64')};
    return cmd.constructor.name==='GetObjectCommand'?{...info,Body:Readable.from([old])}:info;
  }});
  const roles=['builder','approver','publisher'],tokens={beta:{},stable:{}};
  for(const channel of ['beta','stable'])for(const role of roles){
    const token=random();tokens[channel][role]=token;await store.run('INSERT INTO publisher_accounts VALUES(?,?,?,1,?)','pilot-'+channel+'-'+role+'-fixture',role,await sha256(token),now()+3600);
  }
  const authorityCfg={provider,php,reviewPem:await read('review.pem'),ownerPem:await read('owner.pem'),betaRoot:await read('beta-root.json'),stableRoot:await read('stable-root.json'),now};
  await assert.rejects(PublisherAuthority.openProviderPrivatePilot({...authorityCfg,stableRoot:authorityCfg.betaRoot}));
  await assert.rejects(PublisherAuthority.openProviderPrivatePilot({...authorityCfg,provider:{...provider,bucketName:'pos-staging-test'}}));
  await assert.rejects(PublisherAuthority.openProviderPrivatePilot({...authorityCfg,ownerPem:authorityCfg.reviewPem}));
  assert.equal(r2Writes,0);
  authority=await PublisherAuthority.openProviderPrivatePilot(authorityCfg);
  const bundle=async(channel,alt='')=>({ci:await read('ci.json'),decision:await read(channel+alt+'-decision.json'),...(channel==='stable'?{beta:await read('beta-proof.json')}:{}),artifact:await read('artifact.zip'),catalog:await read(channel+alt+'-catalog.json'),package:await read(channel+alt+'-package.json'),archive:await read('release.zip'),manifest:await read('manifest.json'),buildEvidence:await read('build-evidence.json'),sbom:await read('sbom.cdx.json')});
  const beta=await bundle('beta'),stable=await bundle('stable');
  await assert.rejects(authority.draft(tokens.beta.builder,'stable',stable),/channel-specific/);
  await assert.rejects(authority.draft(tokens.stable.builder,'beta',beta),/channel-specific/);
  await assert.rejects(authority.draft(tokens.stable.builder,'stable',await bundle('stable','-wide')),/pilot scope/);
  await assert.rejects(authority.draft(tokens.stable.builder,'stable',await bundle('stable','-wrong')),/pilot scope/);
  await assert.rejects(authority.draft(tokens.stable.builder,'stable',await bundle('stable','-public')),/pilot scope/);
  assert.equal(r2Writes,0);
  await assert.rejects(authority.draft(tokens.stable.builder,'stable',stable),/Beta build/);
  assert.equal(r2Writes,0);
  // Exact Beta release first. No unsigned or unreviewed operation can be promoted.
  await assert.rejects(authority.draft(tokens.beta.builder,'beta',{...beta,archive:Buffer.from('tampered')}));
  const d=await authority.draft(tokens.beta.builder,'beta',beta);
  await assert.rejects(authority.approve(tokens.stable.approver,d.release,d.digest),/outside channel/);
  await assert.rejects(authority.approve(tokens.beta.approver,d.release,d.digest,'stable'),/channel-specific/);
  await assert.rejects(authority.publish(tokens.beta.publisher,d.release));
  await authority.approve(tokens.beta.approver,d.release,d.digest);
  await assert.rejects(authority.publish(tokens.stable.publisher,d.release),/outside channel/);
  await authority.publish(tokens.beta.publisher,d.release);
  assert.equal((await authority.inspect(tokens.stable.builder,'builder','release',d.release)).state,'not_found');
  assert.equal((await fetch('/v1/private/check',stableToken).then(r=>r.json())).state,'no_eligible_release');
  assert.equal((await fetch('/v1/private/check',betaToken).then(r=>r.json())).release,d.release);
  const promoted=await authority.draft(tokens.stable.builder,'stable',stable);
  await authority.approve(tokens.stable.approver,promoted.release,promoted.digest);
  // Snapshot the database to test the original atomic exact Beta-current gate.
  const {backup}=await import('node:sqlite'),snapshot=join(dir,'snapshot.sqlite');await backup(db.db,snapshot);
  const restored=new LocalD1(snapshot,false),restoredStore=new SqlStore(restored);
  try{
    await restoredStore.run("UPDATE releases SET state='withdrawn' WHERE id=?",d.release);
    await assert.rejects(restoredStore.run("UPDATE releases SET state='published' WHERE id=?",promoted.release),/beta not published/);
    assert.equal((await restoredStore.one('SELECT state FROM releases WHERE id=?',promoted.release)).state,'approved');
  }finally{restored.db.close();}
  await assert.rejects(authority.publish(tokens.beta.publisher,promoted.release),/outside channel/);
  await authority.publish(tokens.stable.publisher,promoted.release);
  const offered=await fetch('/v1/private/check',stableToken);assert.equal(offered.status,200);
  const offer=await offered.json();assert.equal(offer.release,promoted.release);assert.equal(offer.visibility,'private');assert.equal(offer.channel,'stable');
  assert.equal((await fetch('/v1/private/grants',betaToken,{release:promoted.release,name:'p0.zip'})).status,404);
  const grantRes=await fetch('/v1/private/grants',stableToken,{release:promoted.release,name:'p0.zip'});assert.equal(grantRes.status,201);
  const grant=await grantRes.json();
  const download=await pilot.fetch(new Request(grant.url,{headers:{'Authorization':grant.authorization,'CF-Connecting-IP':'192.0.2.2',Range:'bytes=0-9'}}),env);
  assert.equal(download.status,206);assert.deepEqual(Buffer.from(await download.arrayBuffer()),stable.archive.subarray(0,10));
  // Application/manager/runtime aggregate uses the same independent package
  // roles and exact reviewed artifact triple across the two channels.
  const entry=async(channel,kind)=>({ci:await read(kind+'-ci.json'),decision:await read(kind+(channel==='stable'?'-stable':'')+'-decision.json'),...(channel==='stable'?{beta:await read(kind+'-beta-proof.json')}:{}),artifact:await read(kind+'-artifact.zip'),package:await read(kind+(channel==='stable'?'-stable':'')+'-package.json'),archive:await read(kind+'-release.zip'),manifest:await read(kind+'-manifest.json'),...(kind==='manager'?{managerAcceptance:await read('manager-manager-acceptance.json')}:{runtimeAcceptance:await read('runtime-runtime-acceptance.json')})});
  const betaTriple={catalog:await read('triple-catalog.json'),entries:[beta,await entry('beta','runtime'),await entry('beta','manager')]};
  const stableTriple={catalog:await read('stable-triple-catalog.json'),entries:[stable,await entry('stable','runtime'),await entry('stable','manager')]};
  await assert.rejects(authority.draft(tokens.stable.builder,'stable',stableTriple),/Beta build/);
  const bt=await authority.draft(tokens.beta.builder,'beta',betaTriple);
  await authority.approve(tokens.beta.approver,bt.release,bt.digest);await authority.publish(tokens.beta.publisher,bt.release);
  const st=await authority.draft(tokens.stable.builder,'stable',stableTriple);
  await authority.approve(tokens.stable.approver,st.release,st.digest);await authority.publish(tokens.stable.publisher,st.release);
  const tripleOffer=await fetch('/v1/private/check',stableToken).then(r=>r.json());
  assert.equal(tripleOffer.release,st.release);assert.equal(tripleOffer.files.length,10);
  assert.deepEqual((await store.all('SELECT package_type FROM release_authority WHERE release_id=? ORDER BY entry_index',st.release)).map(x=>x.package_type),['application','runtime','manager']);
  // Rotate and revoke are still scoped; same enrollment identity preserved.
  const rotation=await fetch('/v1/private/rotate',stableToken,{credential_sha256:await sha256(rotated)});assert.equal(rotation.status,200);assert.equal((await rotation.json()).device,stableDevice.id);
  assert.equal((await fetch('/v1/private/check',stableToken)).status,401);
  assert.equal((await fetch('/v1/private/check',rotated)).status,200);
  assert.notEqual((await fetch('/v1/support/revoke',betaSupport,{device:stableDevice.id})).status,200);
  assert.equal((await fetch('/v1/support/revoke',stableSupport,{device:stableDevice.id})).status,200);
  assert.equal((await fetch('/v1/private/check',rotated)).status,401);
  assert.ok(d1Requests>20);
  objects.set(pilotMarkerKey(),Buffer.from('changed marker'));
  assert.equal((await fetch('/v1/private/check',betaToken)).status,503);
  await assert.rejects(authority.inspect(tokens.stable.builder,'builder','release',promoted.release));
 }finally{authority?.close();db.db.close();await rm(dir,{recursive:true,force:true});}
});

test('actual local D1/R2 runtime: atomic migration, scoped registration survives, private Worker route and binding isolation',async()=>{
 const v={...config,stableRootPin:'1'.repeat(64),betaRootPin:'2'.repeat(64),reviewPin:'3'.repeat(64),ownerPin:'4'.repeat(64)};
 const plan=await renderPrivatePilotMigrationPlan(v);
 const vars=Object.fromEntries(Object.entries(plan.worker.vars).map(([k,value])=>[k,{type:'text',value}]));
 const modules=Object.fromEntries(await Promise.all(['core.mjs','support-admin.mjs','owner-admin.mjs','provider-stable-enrollment.mjs','provider-private-pilot.mjs'].map(async n=>[n,{type:'esm',contents:await readSource(n)}])));
 const mf=new Miniflare({workers:[{config:{name:'pilot-runtime-fixture',compatibilityDate:'2026-12-01',manifest:{mainModule:'provider-private-pilot.mjs',modulesRoot:new URL('../',import.meta.url).pathname,modules},env:{...vars,STABLE_DB:{type:'d1',id:'private-pilot-fixture'},STABLE_PACKAGES:{type:'r2',name:'private-pilot-fixture'}}},dev:{rootPath:new URL('../',import.meta.url).pathname}}],logRequests:false,enableDevRegistry:false,telemetry:{enabled:false}});
 try{
   const db=await mf.getD1Database('STABLE_DB'),bucket=await mf.getR2Bucket('STABLE_PACKAGES'),store=new SqlStore(db);
   for(const name of ['schema.sql','provider-stable-enrollment-schema.sql']){
     await db.batch((await readSource(name)).match(/CREATE TRIGGER[\s\S]*?END;|CREATE (?:TABLE|INDEX)[\s\S]*?;/g).map(s=>db.prepare(s)));
   }
   const enrollmentMark=stableMarker(v),now=Math.floor(Date.now()/1000),token=random(),support=random();
   await store.run('INSERT INTO stable_enrollment_identity VALUES(1,?,?,?,?,?,?)',v.pilotId,v.origin,await sha256(enrollmentMark),v.stableRootPin,v.deliveryPin,v.customerRef);
   await store.run('INSERT INTO customers VALUES(?,1,?)',v.customerRef,'stable');
   await store.run('INSERT INTO support_accounts VALUES(?,?,?,1,?)','pilot-support-stable',v.customerRef,await sha256(support),now+3600);
   const migration=()=>[...(migrationSql.match(/CREATE TRIGGER[\s\S]*?END;|CREATE TABLE[\s\S]*?;|DROP TRIGGER[^;]+;/g).map(s=>db.prepare(s))),...plan.statements.map(x=>db.prepare(x.sql).bind(...x.params))];
   const migrationSql=await readSource(plan.schema_file);
   // No device yet: the batch must roll back including DDL/trigger drops.
   await assert.rejects(db.batch(migration()));
   assert.equal(await store.one("SELECT name FROM sqlite_master WHERE name='private_pilot_identity'"),null);
   const a=await store.issueActivation(await store.support(await sha256(support),now),v.customerRef,null,now);
   const device=await store.enroll(await sha256(a.code),await sha256(token),now);
   await db.batch(migration());
   const before=await store.device(await sha256(token),now);assert.equal(before.id,device.id);
   for(const marker of [plan.existing_enrollment_marker,plan.marker])await bucket.put(marker.key,marker.content,{sha256:marker.sha256,onlyIf:{etagDoesNotMatch:'*'}});
   const response=await mf.dispatchFetch(v.origin+'/v1/private/check',{method:'POST',headers:{'CF-Connecting-IP':'192.0.2.1','Content-Type':'application/json',Authorization:'Bearer '+token},body:'{}'});
   assert.equal(response.status,200);assert.equal((await response.json()).state,'no_eligible_release');
   const denied=await mf.dispatchFetch(v.origin+'/v1/public/check',{method:'POST',headers:{'CF-Connecting-IP':'192.0.2.1','Content-Type':'application/json'},body:JSON.stringify({channel:'stable'})});assert.equal(denied.status,404);
   assert.deepEqual(await store.device(await sha256(token),now),before);
 }finally{await mf.dispose();}
});
