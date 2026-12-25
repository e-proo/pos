import test from 'node:test';
import assert from 'node:assert/strict';
import {createGateway,SqlStore,R2Objects,sha256} from '../core.mjs';
import {TestPublisher} from '../test-publisher.mjs';
import {fixture,verifyFixture,approver,publisher} from './fixtures.mjs';
import {LocalD1,LocalR2} from './local-adapter.mjs';
import {runStagingNetworkSmoke} from '../provider-staging-smoke.mjs';
const customConfig={format:1,mode:'provider-staging',accountId:'a'.repeat(32),databaseId:'12345678-1234-1234-1234-123456789abc',bucketName:'pos-staging-lab',stageId:'b'.repeat(64),origin:'https://pos-staging.example.test',betaRootPin:'c'.repeat(64)};
for(const kind of ['custom-domain','workers-dev-staging'])test('provider field smoke '+kind+' uses exact reviewed digest, two ranges, revokes only newly enrolled fixture and cleans on denial',async()=>{
  const config=kind==='custom-domain'?customConfig:{...customConfig,origin:'https://pos-staging-'+customConfig.stageId.slice(0,16)+'.isolated-lab.workers.dev',routeMode:'workers-dev-staging',workersDevAccount:'isolated-lab'};
  const db=new LocalD1(),bucket=new LocalR2(),store=new SqlStore(db),now=Math.floor(Date.now()/1000),supportToken='2'.repeat(64);
  try{
    await store.run('INSERT INTO customers VALUES(?,?,?)','stg-shop',1,'beta');
    await store.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','stg-support','stg-shop',await sha256(supportToken),1,now+3600);
    const pub=new TestPublisher(store,bucket,verifyFixture,'isolated-test'),f=await fixture(1,now);
    const d=await pub.draft(f);await pub.approve(f.id,d,approver,now);await pub.publish(f.id,publisher,now);
    const gw=createGateway({store,objects:new R2Objects(bucket),origin:config.origin,now:()=>now,remoteIdentity:()=> 'local-test'});
    let calls=0,preflightCalls=0;
    const options={config,customer:'stg-shop',release:f.id,name:'p0.zip',expectedSha:await sha256(f.packages[0].archive),expectedBytes:f.packages[0].archive.length,supportToken,confirm:true,
      preflight:async()=>{preflightCalls++;return {state:'staging_resource_identity_confirmed',commercial:false};},
      fetchImpl:async(url,init)=>{assert.equal(new URL(url).origin,config.origin);assert.equal(init.redirect,'error');calls++;return gw(new Request(url,init));}};
    await assert.rejects(runStagingNetworkSmoke({...options,confirm:false}));await assert.rejects(runStagingNetworkSmoke({...options,customer:'real-shop'}));assert.equal(calls,0);assert.equal(preflightCalls,0);
    const proof=await runStagingNetworkSmoke(options);assert.equal(proof.range_resume_verified,true);assert.equal(proof.archive_bytes,options.expectedBytes);assert.equal(proof.device_revoked,true);assert.equal(proof.revoked_grant_denied,true);assert.equal(proof.commercial,false);assert.ok(!JSON.stringify(proof).includes(supportToken));
    assert.equal((await store.one('SELECT COUNT(*) AS n FROM devices WHERE active=1')).n,0);
    await assert.rejects(runStagingNetworkSmoke({...options,expectedSha:'0'.repeat(64)}),e=>e.cleanupConfirmed===true);
    assert.equal((await store.one('SELECT COUNT(*) AS n FROM devices WHERE active=1')).n,0);
    const lost=async(url,init)=>{const result=await options.fetchImpl(url,init);if(new URL(url).pathname==='/v1/private/enroll'){await result.body?.cancel();throw Error('lost enrollment response '+supportToken);}return result;};
    await assert.rejects(runStagingNetworkSmoke({...options,fetchImpl:lost}),e=>e.cleanupConfirmed===true&&e.enrollmentConfirmed===false&&!e.message.includes(supportToken));
    assert.equal((await store.one('SELECT COUNT(*) AS n FROM devices WHERE active=1')).n,0);
    assert.equal((await store.one('SELECT COUNT(*) AS n FROM devices')).n,3);assert.equal(preflightCalls,3);
  }finally{db.db.close();}
});
