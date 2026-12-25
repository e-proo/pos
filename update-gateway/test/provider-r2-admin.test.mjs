import test from 'node:test';
import assert from 'node:assert/strict';
import {Readable} from 'node:stream';
import {ProviderStagingR2} from '../provider-r2-admin.mjs';
import {stagingMarker,markerKey} from '../provider-staging.mjs';
import {sha256,keyFor} from '../core.mjs';
const config={mode:'provider-staging',accountId:'a'.repeat(32),bucketName:'pos-staging-lab',accessKeyId:'b'.repeat(32),secretAccessKey:'c'.repeat(64),stageId:'d'.repeat(64),origin:'https://pos-staging.example.test',betaRootPin:'e'.repeat(64)};
test('R2 staging transport pins bucket identity and exact SHA, create-only writes, uncertainty and no public operations',async()=>{
  const bytes=Buffer.from(stagingMarker(config)),markerHash=await sha256(bytes),objects=new Map([[markerKey(),bytes]]);
  let calls=0,mode='ok',lastConfig;
  const clientFactory=cfg=>{lastConfig=cfg;return {destroy(){},async send(cmd){
    calls++;const p=cmd.input;assert.equal(p.Bucket,config.bucketName);
    const existing=objects.get(p.Key);
    if(cmd.constructor.name==='PutObjectCommand'){
      assert.equal(p.IfNoneMatch,'*');assert.equal(p.ChecksumAlgorithm,'SHA256');assert.equal(p.ChecksumSHA256,Buffer.from(await sha256(p.Body),'hex').toString('base64'));
      if(existing)throw Object.assign(Error('already exists'),{$metadata:{httpStatusCode:412}});
      objects.set(p.Key,Buffer.from(p.Body));
      if(mode==='lost')throw Error('lost response '+config.secretAccessKey);
      return {$metadata:{httpStatusCode:200}};
    }
    assert.equal(p.ChecksumMode,'ENABLED');
    if(!existing)throw Object.assign(Error('not found'),{$metadata:{httpStatusCode:404}});
    const digest=mode==='wrong-checksum'?'0'.repeat(64):await sha256(existing);
    const meta={ContentLength:existing.length,ChecksumSHA256:Buffer.from(digest,'hex').toString('base64'),$metadata:{httpStatusCode:200}};
    return cmd.constructor.name==='GetObjectCommand'?{...meta,Body:Readable.from([existing])}:meta;
  }};};
  const r2=await ProviderStagingR2.open({...config,clientFactory});
  try{
    assert.equal(lastConfig.endpoint,'https://'+config.accountId+'.r2.cloudflarestorage.com');assert.equal(lastConfig.maxAttempts,1);assert.equal(lastConfig.followRegionRedirects,false);assert.equal(lastConfig.forcePathStyle,true);
    assert.equal(Buffer.from((await r2.get(markerKey())).checksums.sha256).toString('hex'),markerHash);
    const payload=Buffer.from('test package'),sha=await sha256(payload),opts={sha256:sha,onlyIf:{etagDoesNotMatch:'*'}};
    const written=await r2.put(keyFor(sha),payload,opts);assert.equal(written.size,payload.length);
    assert.equal(await r2.put(keyFor(sha),payload,opts),null);
    assert.equal((await r2.head(keyFor(sha))).size,payload.length);
    const before=calls;
    await assert.rejects(r2.put(keyFor(sha),Buffer.from('changed'),opts));await assert.rejects(r2.put(keyFor(sha),payload,{}));await assert.rejects(r2.get(keyFor(sha)));await assert.rejects(r2.head(markerKey()));assert.equal(calls,before);
    const other=Buffer.from('lost response'),otherSha=await sha256(other);mode='lost';
    await assert.rejects(r2.put(keyFor(otherSha),other,{sha256:otherSha,onlyIf:{etagDoesNotMatch:'*'}}),e=>!e.message.includes(config.secretAccessKey));assert.equal(calls,before+1);
    assert.ok(objects.has(keyFor(otherSha)));mode='wrong-checksum';await assert.rejects(r2.head(keyFor(sha)));
    await assert.rejects(ProviderStagingR2.open({...config,clientFactory}));
    const beforeBad=calls;
    await assert.rejects(ProviderStagingR2.open({...config,origin:'https://pos-staging-'+config.stageId.slice(0,16)+'.lab.workers.dev',clientFactory}));
    await assert.rejects(ProviderStagingR2.open({...config,origin:'https://pos-staging-'+config.stageId.slice(0,16)+'.lab.workers.dev',routeMode:'workers-dev-staging',workersDevAccount:'other',clientFactory}));
    await assert.rejects(ProviderStagingR2.open({...config,mode:'production',clientFactory}));await assert.rejects(ProviderStagingR2.open({...config,bucketName:'production',clientFactory}));assert.equal(calls,beforeBad);
    assert.equal(typeof r2.delete,'undefined');assert.equal(typeof r2.list,'undefined');
  }finally{r2.close();}
});
