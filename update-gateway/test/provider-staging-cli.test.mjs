import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp,mkdir,writeFile,symlink,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {parseAction,parseStagingConfig,renderStagingWorkerConfig,renderStagingIdentityPlan,loadStagingBundle,runStaging} from '../provider-staging-cli.mjs';
const config={format:1,mode:'provider-staging',accountId:'a'.repeat(32),databaseId:'12345678-1234-1234-1234-123456789abc',bucketName:'pos-staging-lab',stageId:'b'.repeat(64),origin:'https://pos-staging.example.test',betaRootPin:'c'.repeat(64)};
test('staging operator CLI requires exact target, local bundle, per-action role and explicit mutation; no automatic publish',async()=>{
 const root=await mkdtemp(join(tmpdir(),'pos-cli-test-'));
 try{
  const configFile=join(root,'config.json'),keys=join(root,'keys'),bundle=join(root,'bundle'),p0=join(bundle,'p0');
  await mkdir(keys);await mkdir(bundle);await mkdir(p0);
  await writeFile(configFile,JSON.stringify(config));for(const name of ['review.pem','owner.pem','beta-root.json','stable-root.json'])await writeFile(join(keys,name),'synthetic public file');
  await writeFile(join(bundle,'catalog.json'),'catalog');
  for(const f of ['ci.json','decision.json','artifact.zip','package.json','manifest.json','release.zip','build-evidence.json','sbom.cdx.json'])await writeFile(join(p0,f),f);
  assert.equal((await loadStagingBundle(bundle)).entries.length,1);
  const wrangler=renderStagingWorkerConfig(config);assert.equal(wrangler.workers_dev,false);assert.equal(wrangler.preview_urls,false);assert.equal(wrangler.routes[0].previews_enabled,false);assert.equal(wrangler.d1_databases[0].binding,'STAGING_DB');assert.equal(wrangler.r2_buckets[0].binding,'STAGING_PACKAGES');assert.ok(!JSON.stringify(wrangler).includes('TOKEN'));
  const pins={review_pin:'d'.repeat(64),owner_pin:'e'.repeat(64),beta_root_pin:config.betaRootPin,stable_root_pin:'f'.repeat(64)};
  const plan=await renderStagingIdentityPlan(config,pins);assert.equal(plan.commercial,false);assert.equal(plan.identity_batch.length,2);assert.equal(plan.marker.only_if_absent,true);assert.equal(plan.marker.sha256,await (await import('../core.mjs')).sha256(plan.marker.content));
  await assert.rejects(renderStagingIdentityPlan(config,{...pins,owner_pin:pins.review_pin}));
  assert.throws(()=>parseStagingConfig({...config,mode:'production'}));assert.throws(()=>parseStagingConfig({...config,token:'secret'}));
  assert.throws(()=>parseAction([configFile,keys,'publish','release']));assert.throws(()=>parseAction([configFile,keys,'execute','anything','--confirm-staging']));
  let opened=0,closed=0;const actions=[];
  const env={POS_STAGING_D1_TOKEN:'dummy-d1',POS_STAGING_R2_ACCESS_KEY:'dummy-access',POS_STAGING_R2_SECRET_KEY:'dummy-secret',POS_STAGING_BUILDER_TOKEN:'1'.repeat(64),POS_STAGING_APPROVER_TOKEN:'2'.repeat(64),POS_STAGING_PUBLISHER_TOKEN:'3'.repeat(64)};
  const open=async c=>{opened++;assert.equal(c.provider.mode,'provider-staging');assert.equal(c.provider.bucketName,config.bucketName);return {
    close(){closed++;},async inspect(token,role,kind,value){assert.equal(token,env.POS_STAGING_BUILDER_TOKEN);assert.equal(role,'builder');return {state:'draft',kind,value,commercial:false};},async draft(token,channel,data){assert.equal(token,env.POS_STAGING_BUILDER_TOKEN);assert.equal(channel,'beta');assert.equal(data.entries.length,1);actions.push('draft');return {release:'release',digest:'a'.repeat(64)};},
    async approve(token,r,d){assert.equal(token,env.POS_STAGING_APPROVER_TOKEN);assert.equal(r,'release');assert.equal(d,'a'.repeat(64));actions.push('approve');},
    async publish(token,r){assert.equal(token,env.POS_STAGING_PUBLISHER_TOKEN);assert.equal(r,'release');actions.push('publish');},
    async withdraw(token,r){assert.equal(token,env.POS_STAGING_PUBLISHER_TOKEN);assert.equal(r,'release');actions.push('withdraw');}
  };};
  const call=(args,overrides={})=>runStaging([configFile,keys,...args],{...env,...overrides},{open});
  await assert.rejects(call(['draft',bundle]));assert.equal(opened,0);
  await writeFile(join(p0,'private.pem'),'unexpected');await assert.rejects(call(['draft',bundle,'--confirm-staging']));assert.equal(opened,0);await rm(join(p0,'private.pem'));
  await rm(join(p0,'manifest.json'));await symlink(join(keys,'review.pem'),join(p0,'manifest.json'));await assert.rejects(call(['draft',bundle,'--confirm-staging']));assert.equal(opened,0);await rm(join(p0,'manifest.json'));await writeFile(join(p0,'manifest.json'),'manifest');
  assert.equal((await call(['preflight'])).commercial,false);assert.deepEqual(actions,[]);
  const draft=await call(['draft',bundle,'--confirm-staging']);assert.equal(draft.state,'drafted');assert.deepEqual(actions,['draft']);
  await assert.rejects(call(['approve','release','a'.repeat(64),'--confirm-staging'],{POS_STAGING_APPROVER_TOKEN:undefined}));assert.equal(opened,2);
  await call(['approve','release','a'.repeat(64),'--confirm-staging']);assert.equal((await call(['publish','release','--confirm-staging'])).state,'published_staging_only');
  await call(['withdraw','release','--confirm-staging']);assert.deepEqual(actions,['draft','approve','publish','withdraw']);assert.equal(opened,5);assert.equal(closed,5);
  assert.equal((await call(['status','release','builder'])).kind,'release');assert.equal((await call(['status-catalog','a'.repeat(64),'builder'])).kind,'catalog');assert.deepEqual(actions,['draft','approve','publish','withdraw']);assert.equal(opened,7);assert.equal(closed,7);
  assert.throws(()=>parseAction([configFile,keys,'status','release','public']));
 }finally{await rm(root,{recursive:true,force:true});}
});

test('workers.dev opt-in is exact dedicated synthetic stage, cannot enable previews or custom route',async()=>{
 const name='pos-staging-'+config.stageId.slice(0,16),account='isolated-testing';
 const origin='https://'+name+'.'+account+'.workers.dev';
 const v={...config,origin,routeMode:'workers-dev-staging',workersDevAccount:account};
 assert.deepEqual(parseStagingConfig(v),v);
 const w=renderStagingWorkerConfig(v);
 assert.equal(w.name,name);assert.equal(w.workers_dev,true);assert.equal(w.preview_urls,false);assert.deepEqual(w.routes,[]);
 assert.equal(w.vars.POS_STAGING_ROUTE_MODE,'workers-dev-staging');assert.equal(w.vars.POS_STAGING_WORKERS_DEV_ACCOUNT,account);
 assert.equal(w.vars.POS_STAGING_ORIGIN,origin);assert.equal(w.vars.POS_GATEWAY_MODE,'provider-staging');
 for(const wrong of [{...config,origin},{...v,workersDevAccount:'other'},{...v,origin:config.origin},{...v,routeMode:'production'},{...v,mode:'production'},{...v,origin:'https://preview-'+name+'.'+account+'.workers.dev'},{...v,origin:origin+'/anything'},{...v,origin:origin+':443'},{...v,origin:'http://'+name+'.'+account+'.workers.dev'},{...v,stageId:'0'.repeat(64)},{...v,origin:origin+'\n'},{...v,origin:'https://'+name+'.'+account+'\n.workers.dev'},{...v,stageId:config.stageId+'\n'},{...v,betaRootPin:config.betaRootPin+'\n'},{...v,preview_urls:true}])assert.throws(()=>parseStagingConfig(wrong));
 const pins={review_pin:'d'.repeat(64),owner_pin:'e'.repeat(64),beta_root_pin:config.betaRootPin,stable_root_pin:'f'.repeat(64)};
 const plan=await renderStagingIdentityPlan(v,pins);const legacy=await renderStagingIdentityPlan(config,pins);
 assert.equal(plan.identity_batch[1].params[1],origin);assert.notEqual(plan.marker.sha256,legacy.marker.sha256);
 assert.equal(plan.commercial,false);assert.equal(plan.marker.only_if_absent,true);
});
