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
import {SqlStore,sha256,random} from '../core.mjs';
import {PublisherAuthority} from '../publisher-authority.mjs';
import {stagingMarker,markerKey} from '../provider-staging.mjs';
const exec=promisify(execFile),php=process.env.POS_TEST_PHP??'php';
for(const kind of ['custom-domain','workers-dev-staging'])test('staging authority '+kind+' uses both attested transports, exact PHP review and separate roles; no Stable/public or production',async()=>{
  const dir=await mkdtemp(join(tmpdir(),'pos-staging-authority-')),db=new LocalD1();const store=new SqlStore(db);
  try{
    await exec(php,[fileURLToPath(new URL('../../tools/acceptance/pos-publisher-authority-fixture.php',import.meta.url)),dir,'staging'],{timeout:90000,maxBuffer:2*1024*1024});
    const read=n=>readFile(join(dir,n)),pins=JSON.parse(await read('pins.json')),now=()=>pins.now;
    db.db.exec(await readFile(new URL('../provider-staging-schema.sql',import.meta.url),'utf8'));
    await store.run('INSERT INTO publisher_policy VALUES(1,?,?,?,?)',pins.review_pin,pins.owner_pin,pins.beta_root_pin,pins.stable_root_pin);
    const provider={mode:'provider-staging',accountId:'a'.repeat(32),databaseId:'12345678-1234-1234-1234-123456789abc',bucketName:'pos-staging-test',token:'fake-provider-admin-token',accessKeyId:'b'.repeat(32),secretAccessKey:'c'.repeat(64),stageId:'d'.repeat(64),origin:'https://pos-staging.example.test',betaRootPin:pins.beta_root_pin};
    if(kind==='workers-dev-staging')Object.assign(provider,{origin:'https://pos-staging-'+provider.stageId.slice(0,16)+'.isolated-lab.workers.dev',routeMode:kind,workersDevAccount:'isolated-lab'});
    const marker=stagingMarker(provider);
    await store.run('INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)',provider.stageId,provider.origin,await sha256(marker),pins.beta_root_pin);
    const objects=new Map([[markerKey(),Buffer.from(marker)]]);let d1Requests=0,r2Writes=0;
    provider.fetchImpl=async(url,opts)=>{
      assert.equal(url,'https://api.cloudflare.com/client/v4/accounts/'+provider.accountId+'/d1/database/'+provider.databaseId+'/query');assert.equal(opts.redirect,'error');
      d1Requests++;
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
      assert.equal(cfg.endpoint,'https://'+provider.accountId+'.r2.cloudflarestorage.com');const p=cmd.input;assert.equal(p.Bucket,provider.bucketName);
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
    const tokens={builder:random(),approver:random(),publisher:random()};
    for(const name of Object.keys(tokens))await store.run('INSERT INTO publisher_accounts VALUES(?,?,?,1,?)','stg-'+name,name,await sha256(tokens[name]),now()+3600);
    await store.run('INSERT INTO customers VALUES(?,?,?)','stg-customer-test-1',1,'beta');
    const reviewPem=await read('review.pem'),ownerPem=await read('owner.pem'),betaRoot=await read('beta-root.json'),stableRoot=await read('stable-root.json');
    const cfg={provider,php,reviewPem,ownerPem,betaRoot,stableRoot,now};
    assert.throws(()=>new PublisherAuthority({store,bucket:{},php,reviewPem,ownerPem,betaRoot,stableRoot,mode:'provider-staging'}));
    if(kind==='workers-dev-staging'){
      await assert.rejects(PublisherAuthority.openProviderStaging({...cfg,provider:{...provider,routeMode:undefined}}));
      await assert.rejects(PublisherAuthority.openProviderStaging({...cfg,provider:{...provider,workersDevAccount:'wrong'}}));
      assert.equal(d1Requests,0);
    }
    await assert.rejects(PublisherAuthority.openProviderStaging({...cfg,ownerPem:reviewPem}));
    assert.equal(r2Writes,0);
    const authority=await PublisherAuthority.openProviderStaging(cfg);
    try{
      const bundle={ci:await read('ci.json'),decision:await read('beta-decision.json'),artifact:await read('artifact.zip'),catalog:await read('beta-catalog.json'),package:await read('beta-package.json'),archive:await read('release.zip'),manifest:await read('manifest.json'),buildEvidence:await read('build-evidence.json'),sbom:await read('sbom.cdx.json')};
      await assert.rejects(authority.draft(tokens.builder,'stable',bundle));assert.equal(r2Writes,0);
      await assert.rejects(authority.draft(tokens.builder,'beta',{...bundle,archive:Buffer.from('tampered')}));assert.equal(r2Writes,0);
      const sha=await sha256(bundle.catalog);assert.equal((await authority.inspect(tokens.builder,'builder','catalog',sha)).state,'not_found');
      const draft=await authority.draft(tokens.builder,'beta',bundle);assert.ok(r2Writes>0);
      const recovered=await authority.inspect(tokens.builder,'builder','catalog',sha);assert.equal(recovered.release,draft.release);assert.equal(recovered.digest,draft.digest);assert.equal(recovered.state,'draft');assert.equal(recovered.current_head,false);
      await assert.rejects(authority.inspect(tokens.builder,'publisher','release',draft.release));
      await assert.rejects(authority.publish(tokens.publisher,draft.release));
      await assert.rejects(authority.approve(tokens.builder,draft.release,draft.digest));
      await authority.approve(tokens.approver,draft.release,draft.digest);
      assert.equal((await authority.inspect(tokens.approver,'approver','release',draft.release)).state,'approved');
      await authority.publish(tokens.publisher,draft.release);
      assert.equal((await store.current('beta','private',0,now(),'stg-customer-test-1')).id,draft.release);
      assert.equal(await store.current('stable','public',0,now()),null);
      assert.equal((await authority.inspect(tokens.publisher,'publisher','release',draft.release)).current_head,true);
      await authority.withdraw(tokens.publisher,draft.release);
      const withdrawn=await authority.inspect(tokens.publisher,'publisher','release',draft.release);assert.equal(withdrawn.state,'withdrawn');assert.equal(withdrawn.current_head,false);
      assert.equal(await store.current('beta','private',0,now(),'stg-customer-test-1'),null);
      assert.ok(d1Requests>10);
      objects.set(markerKey(),Buffer.from('changed marker'));
      await assert.rejects(authority.draft(tokens.builder,'beta',bundle));
      assert.equal(await store.current('beta','private',0,now(),'stg-customer-test-1'),null);
    }finally{authority.close();}
  }finally{db.db.close();await rm(dir,{recursive:true,force:true});}
});
