import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {Miniflare} from 'miniflare';
import {SqlStore,sha256} from '../core.mjs';
import staging,{markerKey,stagingMarker,verifyStagingBindings} from '../provider-staging.mjs';
const stageId='a'.repeat(64),betaRootPin='b'.repeat(64);
const worker='pos-staging-'+stageId.slice(0,16),account='isolated-lab';
const sql=name=>readFileSync(new URL('../'+name,import.meta.url),'utf8');
const statements=s=>s.match(/CREATE TRIGGER[\s\S]*?END;|CREATE (?:TABLE|INDEX)[\s\S]*?;/g);
for(const kind of ['custom-domain','workers-dev-staging'])test('separate provider staging '+kind+' requires matching identities, pins and ingress; no customer production',async()=>{
  const workersDev=kind==='workers-dev-staging';
  const origin=workersDev?'https://'+worker+'.'+account+'.workers.dev':'https://pos-staging.example.test';
  const marker=stagingMarker({stageId,origin,betaRootPin});
  const routeEnv=workersDev?{POS_STAGING_ROUTE_MODE:'workers-dev-staging',POS_STAGING_WORKERS_DEV_ACCOUNT:account}:{};
  const mfRouteEnv=Object.fromEntries(Object.entries(routeEnv).map(([k,value])=>[k,{type:'text',value}]));
  assert.throws(()=>stagingMarker({stageId,origin:'https://updates.example.test',betaRootPin}));
  assert.throws(()=>stagingMarker({stageId,origin:'https://pos-staging.name.workers.dev',betaRootPin}));
  for(const host of ['https://preview-'+worker+'.'+account+'.workers.dev','https://'+worker+'.a.b.workers.dev','http://'+worker+'.'+account+'.workers.dev','https://'+worker+'.'+account+'.workers.dev:443','https://'+worker+'.'+account+'.workers.dev/','https://'+worker+'.'+account+'.workers.dev.evil.invalid','https://pos-staging-'+'0'.repeat(16)+'.'+account+'.workers.dev'])
    assert.throws(()=>stagingMarker({stageId,origin:host,betaRootPin}));
  const mf=new Miniflare({workers:[{config:{
    name:'pos-staging-test',compatibilityDate:'2026-12-01',manifest:{mainModule:'provider-staging.mjs',modulesRoot:new URL('../',import.meta.url).pathname,modules:Object.fromEntries(['core.mjs','provider-staging.mjs','support-admin.mjs','owner-admin.mjs'].map(n=>[n,{type:'esm',contents:sql(n)}]))},
    env:{...mfRouteEnv,...(workersDev?{POS_STAGING_ADMIN_UI:{type:'text',value:'enabled'},POS_STAGING_OWNER_UI:{type:'text',value:'enabled'}}:{}),POS_GATEWAY_MODE:{type:'text',value:'provider-staging'},POS_STAGING_ORIGIN:{type:'text',value:origin},POS_STAGING_ID:{type:'text',value:stageId},POS_STAGING_BETA_ROOT_PIN:{type:'text',value:betaRootPin},STAGING_DB:{type:'d1',id:'pos-staging-test'},STAGING_PACKAGES:{type:'r2',name:'pos-staging-test'}}
  },dev:{rootPath:new URL('../',import.meta.url).pathname}}],logRequests:false,enableDevRegistry:false,telemetry:{enabled:false}});
  try{
    const db=await mf.getD1Database('STAGING_DB'),bucket=await mf.getR2Bucket('STAGING_PACKAGES'),s=new SqlStore(db);
    await db.batch(statements(sql('schema.sql')).map(x=>db.prepare(x)));
    await db.batch(statements(sql('provider-staging-schema.sql')).map(x=>db.prepare(x)));
    const now=Math.floor(Date.now()/1000);
    const dispatch=(route,body,token)=>mf.dispatchFetch(origin+'/v1/'+route,{method:'POST',headers:{'CF-Connecting-IP':'192.0.2.1','Content-Type':'application/json',...(token?{Authorization:'Bearer '+token}:{})},body:JSON.stringify(body)});
    assert.equal((await dispatch('private/check',{},'e'.repeat(64))).status,503);
    await assert.rejects(s.run('INSERT INTO customers VALUES(?,?,?)','stg-early',1,'beta'));
    await assert.rejects(s.run('INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)',stageId,origin,await sha256(marker),betaRootPin));
    await s.run('INSERT INTO publisher_policy VALUES(1,?,?,?,?)','c'.repeat(64),'d'.repeat(64),betaRootPin,'f'.repeat(64));
    await s.run('INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)',stageId,origin,await sha256(marker),betaRootPin);
    assert.equal((await dispatch('private/check',{},'e'.repeat(64))).status,503);
    await bucket.put(markerKey(),'wrong',{sha256:await sha256('wrong')});
    assert.equal((await dispatch('private/check',{},'e'.repeat(64))).status,503);
    await bucket.delete(markerKey()); // isolated fixture only, never used by Worker.
    await bucket.put(markerKey(),marker,{sha256:await sha256(marker),onlyIf:{etagDoesNotMatch:'*'}});
    assert.ok(await verifyStagingBindings({db,bucket,stageId,origin,betaRootPin}));
    await assert.rejects(verifyStagingBindings({db,bucket,stageId:'0'.repeat(64),origin,betaRootPin}));
    await assert.rejects(verifyStagingBindings({db,bucket,stageId,origin,betaRootPin:'0'.repeat(64)}));
    await assert.rejects(verifyStagingBindings({db,bucket,stageId,origin:workersDev?'https://pos-staging.example.test':'https://'+worker+'.'+account+'.workers.dev',betaRootPin}));
    await assert.rejects(s.run('UPDATE provider_staging_identity SET origin=? WHERE id=1','https://pos-staging.other.test'));
    await assert.rejects(s.run('DELETE FROM provider_staging_identity'));
    await assert.rejects(s.run('INSERT INTO customers VALUES(?,?,?)','real-customer',1,'beta'));
    await assert.rejects(s.run('INSERT INTO customers VALUES(?,?,?)','stg-stable',1,'stable'));
    await s.run('INSERT INTO customers VALUES(?,?,?)','stg-shop',1,'beta');
    await assert.rejects(s.run('UPDATE customers SET channel=? WHERE id=?','stable','stg-shop'));
    const support='1'.repeat(64),device='2'.repeat(64);
    const directEnv={POS_GATEWAY_MODE:'provider-staging',POS_STAGING_ID:stageId,POS_STAGING_ORIGIN:origin,POS_STAGING_BETA_ROOT_PIN:betaRootPin,STAGING_DB:db,STAGING_PACKAGES:bucket,...routeEnv};
    const direct=(url,overrides={})=>staging.fetch(new Request(url+'/v1/private/check',{method:'POST',headers:{'CF-Connecting-IP':'192.0.2.1','Content-Type':'application/json',Authorization:'Bearer '+device},body:'{}'}),{...directEnv,...overrides});
    assert.equal((await direct('https://preview.invalid')).status,404);
    assert.equal((await direct(origin,{POS_GATEWAY_MODE:'production'})).status,503);
    if(workersDev){
      assert.equal((await direct(origin,{POS_STAGING_ROUTE_MODE:undefined})).status,503);
      assert.equal((await direct(origin,{POS_STAGING_WORKERS_DEV_ACCOUNT:'different'})).status,503);
      assert.equal((await direct(origin,{POS_STAGING_ROUTE_MODE:'custom-domain'})).status,503);
    }else{
      assert.equal((await direct(origin,{POS_STAGING_ROUTE_MODE:'workers-dev-staging',POS_STAGING_WORKERS_DEV_ACCOUNT:account})).status,503);
    }
    await assert.rejects(s.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','real-admin','stg-shop',await sha256(support),1,now+3600));
    await s.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','stg-admin','stg-shop',await sha256(support),1,now+3600);
    assert.equal((await dispatch('public/check',{channel:'stable'})).status,404);
    assert.equal((await dispatch('publisher/publish',{},support)).status,404);
    assert.equal((await staging.fetch(new Request(origin+'/v1/private/check',{method:'POST',body:'{}'}),{POS_GATEWAY_MODE:'provider-staging',POS_STAGING_ID:stageId,POS_STAGING_ORIGIN:origin,POS_STAGING_BETA_ROOT_PIN:betaRootPin,STAGING_DB:db,STAGING_PACKAGES:bucket})).status,503);
    // Optional owner schema is exercised against actual local D1, not a mock.
    const dashboard=await mf.dispatchFetch(origin+'/admin',{headers:{'CF-Connecting-IP':'192.0.2.1'}});
    assert.equal(dashboard.status,workersDev?200:404);
    if(workersDev){
      assert.match(await dashboard.text(),/value="owner"/);
      await db.batch(statements(sql('owner-admin-schema.sql')).map(x=>db.prepare(x)));
      const owner='3'.repeat(64);
      await s.run('INSERT INTO owner_admin_accounts VALUES(?,?,?,?,?)','stg-owner-fixture',await sha256(owner),1,now-1,now+3600);
      assert.equal((await dispatch('owner/overview',{after:null},support)).status,401);
      assert.equal((await dispatch('support/overview',{customer:null,customer_after:null,device_after:null},owner)).status,401);
      const created='stg-customer-admin-fixture';
      assert.equal((await dispatch('owner/customer-create',{customer:created,confirm:'CREATE '+created},owner)).status,201);
      const overview=await dispatch('owner/overview',{after:null},owner);
      assert.equal(overview.status,200);
      assert.deepEqual((await overview.json()).customers.items.map(x=>x.id),[created]);
      assert.equal((await dispatch('owner/customer-status',{customer:created,active:false,expected_active:true,confirm:'SUSPEND '+created},owner)).status,200);
      assert.equal((await dispatch('owner/customer-status',{customer:created,active:false,expected_active:true,confirm:'SUSPEND '+created},owner)).status,409);
      assert.equal((await dispatch('owner/customer-status',{customer:created,active:true,expected_active:false,confirm:'ENABLE '+created},owner)).status,200);
      assert.equal((await s.one('SELECT count(*) AS n FROM owner_customer_audit')).n,3);
      await assert.rejects(s.run('DELETE FROM owner_customer_audit'));
      // Origin, exact bound staging identity, and ingress still apply to the admin UI.
      assert.equal((await staging.fetch(new Request(origin+'/admin'),{...directEnv,POS_STAGING_ADMIN_UI:'enabled',POS_STAGING_OWNER_UI:'enabled'})).status,503);
      assert.equal((await staging.fetch(new Request(origin+'/admin',{headers:{'CF-Connecting-IP':'192.0.2.1'}}),{...directEnv,POS_STAGING_ADMIN_UI:'enabled',POS_STAGING_OWNER_UI:'enabled',POS_STAGING_BETA_ROOT_PIN:'0'.repeat(64)})).status,503);
    }else{
      assert.equal((await dispatch('owner/overview',{after:null},support)).status,404);
      assert.equal((await dispatch('support/overview',{customer:null,customer_after:null,device_after:null},support)).status,404);
    }
    const res=await dispatch('support/activation',{customer:'stg-shop',replace:null},support);assert.equal(res.status,201,await res.clone().text());
    const activation=await res.json();
    const enrolled=await dispatch('private/enroll',{code:activation.code,credential_sha256:await sha256(device)});assert.equal(enrolled.status,201,await enrolled.clone().text());
    const identity=await enrolled.json();assert.equal(identity.channel,'beta');
    const checked=await dispatch('private/check',{},device);assert.equal(checked.status,200,await checked.clone().text());assert.equal((await checked.json()).state,'no_eligible_release');
    assert.equal((await dispatch('support/revoke',{device:identity.device},support)).status,200);
    assert.equal((await dispatch('private/check',{},device)).status,401);
  }finally{await mf.dispose();}
});
