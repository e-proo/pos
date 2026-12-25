import test from 'node:test';
import assert from 'node:assert/strict';
import {ProviderStagingD1} from '../provider-d1-admin.mjs';
import {DatabaseSync} from 'node:sqlite';
import {stagingMarker} from '../provider-staging.mjs';
import {sha256} from '../core.mjs';
const stageId='a'.repeat(64),origin='https://pos-staging.example.test',betaRootPin='b'.repeat(64);
const config={stageId,origin,betaRootPin,mode:'provider-staging',accountId:'a'.repeat(32),databaseId:'12345678-1234-1234-1234-123456789abc',token:'private-test-token-not-real'};
const response=value=>new Response(JSON.stringify(value),{headers:{'content-type':'application/json'}});
test('D1 staging transport preserves typed bindings and single atomic request; cannot redirect, replay or leak provider error',async()=>{
  const local=new DatabaseSync(':memory:');local.exec('CREATE TABLE t (id INTEGER PRIMARY KEY,v TEXT UNIQUE,n INTEGER)');
  const marker=stagingMarker({stageId,origin,betaRootPin}),digest=await sha256(marker);
  local.exec('CREATE TABLE provider_staging_identity(id INTEGER, stage_id TEXT, origin TEXT, marker_sha TEXT,beta_root_pin TEXT); CREATE TABLE publisher_policy(id INTEGER,beta_root_pin TEXT)');
  local.prepare('INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)').run(stageId,origin,digest,betaRootPin);local.prepare('INSERT INTO publisher_policy VALUES(1,?)').run(betaRootPin);
  let calls=0,replyMode='ok';
  const bucket={get:async()=>({size:Buffer.byteLength(marker),checksums:{sha256:Uint8Array.from(Buffer.from(digest,'hex')).buffer},text:async()=>marker})};
  const fetchImpl=async(url,opts)=>{
    assert.equal(url,'https://api.cloudflare.com/client/v4/accounts/'+config.accountId+'/d1/database/'+config.databaseId+'/query');
    assert.equal(opts.method,'POST');assert.equal(opts.redirect,'error');assert.equal(opts.headers.Authorization,'Bearer '+config.token);
    calls++;
    if(replyMode==='redirect')throw Error('redirect includes secret '+config.token);
    const {batch}=JSON.parse(opts.body);
    assert.ok(Array.isArray(batch));
    local.exec('BEGIN');
    let rows;
    try{
      rows=batch.map(({sql,params})=>{
        const s=local.prepare(sql);
        if(/^SELECT/i.test(sql))return {success:true,results:s.all(...params),meta:{changes:0,served_by_primary:true}};
        const n=s.run(...params);return {success:true,results:[],meta:{changes:Number(n.changes),served_by_primary:true}};
      });
      local.exec('COMMIT');
    }catch{local.exec('ROLLBACK');return response({success:false,errors:[{message:config.token}],result:null});}
    if(replyMode==='lost')throw Error('response lost '+config.token);
    if(replyMode==='replica')rows[0].meta.served_by_primary=false;
    return response({success:true,errors:[],result:rows});
  };
  const adapter=await ProviderStagingD1.open({...config,bucket,fetchImpl});
  try{
    const q=(sql,...v)=>adapter.prepare(sql).bind(...v);
    const first=await adapter.batch([q('INSERT INTO t VALUES (?,?,?)',1,'one',null),q('INSERT INTO t VALUES (?,?,?)',2,'two',5)]);
    assert.equal(calls,2);assert.equal(first[0].meta.changes,1);
    assert.deepEqual(await q('SELECT * FROM t WHERE id=?',1).first(),{id:1,v:'one',n:null});
    await assert.rejects(adapter.batch([q('INSERT INTO t VALUES (?,?,?)',3,'three',0),q('INSERT INTO t VALUES (?,?,?)',4,'one',0)]),e=>!e.message.includes(config.token)&&/not confirmed/.test(e.message));
    assert.equal(local.prepare('SELECT COUNT(*) AS n FROM t').get().n,2);
    const before=calls;
    await assert.rejects(adapter.batch([{}]));assert.equal(calls,before);
    assert.throws(()=>q('DROP TABLE t'));assert.throws(()=>q('SELECT 1; DROP TABLE t'));
    assert.throws(()=>q('SELECT ?',true));
    assert.throws(()=>new ProviderStagingD1(config));
    await assert.rejects(ProviderStagingD1.open({...config,origin:'https://pos-staging-'+stageId.slice(0,16)+'.lab.workers.dev',bucket,fetchImpl}));
    await assert.rejects(ProviderStagingD1.open({...config,origin:'https://pos-staging-'+stageId.slice(0,16)+'.lab.workers.dev',routeMode:'workers-dev-staging',workersDevAccount:'other',bucket,fetchImpl}));
    await assert.rejects(ProviderStagingD1.open({...config,mode:'production',bucket,fetchImpl}));assert.equal(calls,before);
    await assert.rejects(ProviderStagingD1.open({...config,stageId:'0'.repeat(64),bucket,fetchImpl}));assert.equal(calls,before+1);
    const afterAttest=calls;
    replyMode='redirect';await assert.rejects(q('SELECT * FROM t').all(),e=>!e.message.includes(config.token));assert.equal(calls,afterAttest+1);
    replyMode='lost';await assert.rejects(q('INSERT INTO t VALUES (?,?,?)',5,'five',9).run(),e=>!e.message.includes(config.token));assert.equal(calls,afterAttest+2);
    assert.equal(local.prepare('SELECT n FROM t WHERE id=5').get().n,9);
    replyMode='replica';await assert.rejects(q('SELECT * FROM t').all());assert.equal(calls,afterAttest+3);
  }finally{local.close();}
});
