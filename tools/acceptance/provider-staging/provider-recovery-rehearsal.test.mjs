// Offline synthetic rehearsal only. An export from the restored target is
// not its own source of trust. The maintainer must fence writes and retain an
// independent latest checkpoint before reopening a recovered provider.
import test from 'node:test';
import assert from 'node:assert/strict';
import {backup} from 'node:sqlite';
import {mkdtemp,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {createHash} from 'node:crypto';
import {fixture,verifyFixture,approver,publisher,support} from '../../../update-gateway/test/fixtures.mjs';
import {createGateway,SqlStore,R2Objects,sha256,keyFor} from '../../../update-gateway/core.mjs';
import {TestPublisher} from '../../../update-gateway/test-publisher.mjs';
import {LocalD1,LocalR2} from '../../../update-gateway/test/local-adapter.mjs';

const now=1760000000;
const origin='https://recovery.test';
const digest=value=>createHash('sha256').update(JSON.stringify(value)).digest('hex');

// Capture all metadata, including credential history, activations, authority,
// withdrawal, heads and audit (not just currently published release records).
// Only the digest leaves this synthetic process. The writer fence is required
// for a consistent logical export; this function cannot establish it itself.
async function checkpoint(store){
  assert.equal((await store.one('PRAGMA integrity_check')).integrity_check,'ok');
  assert.deepEqual(await store.all('PRAGMA foreign_key_check'),[]);
  const schema=await store.all("SELECT type,name,tbl_name,sql FROM sqlite_schema WHERE name NOT LIKE 'sqlite_%' ORDER BY type,name");
  const tables=[];
  for(const {type,name} of schema){
    if(type!=='table')continue;
    assert.match(name,/^[a-z_]+$/);
    const rows=await store.all('SELECT * FROM "'+name+'"');
    tables.push([name,rows.length,digest(rows.map(row=>JSON.stringify(Object.entries(row).sort(([a],[b])=>a<b?-1:a>b?1:0))).sort())]);
  }
  return digest({schema,tables});
}

async function verifyRestore(store,bucket,independentLatestPin){
  assert.match(independentLatestPin,/^[0-9a-f]{64}$/);
  assert.equal(await checkpoint(store),independentLatestPin,'restored metadata does not match latest independently pinned checkpoint');
  for(const {sha,bytes} of await store.all('SELECT sha,bytes FROM blobs ORDER BY sha')){
    const object=await bucket.get(keyFor(sha));
    assert.ok(object&&object.size===bytes,'object unavailable or wrong length');
    const h=createHash('sha256');let count=0;
    for await(const chunk of object.body){count+=chunk.byteLength;h.update(chunk);}
    assert.equal(count,bytes);
    assert.equal(h.digest('hex'),sha,'restored object checksum mismatch');
  }
}

async function copyObjects(store,source){
  const target=new LocalR2();
  for(const {sha,bytes} of await store.all('SELECT sha,bytes FROM blobs')){
    const object=await source.get(keyFor(sha));
    const data=new Uint8Array(await new Response(object.body).arrayBuffer());
    assert.equal(data.length,bytes);
    assert.ok(await target.put(keyFor(sha),data,{sha256:sha,onlyIf:{etagDoesNotMatch:'*'}}));
  }
  return target;
}

test('old pre-revocation snapshot remains inaccessible; only independently pinned latest state can reopen',async()=>{
  const dir=await mkdtemp(join(tmpdir(),'pos-recovery-rehearsal-'));
  const db=new LocalD1(),store=new SqlStore(db),bucket=new LocalR2();
  let stale,restored;
  try{
    const p=new TestPublisher(store,bucket,verifyFixture,'isolated-test');
    const token=await p.device({id:'revoked',customer:'customer',channel:'beta',actor:support,now});
    const other=await p.device({id:'retained',customer:'other',channel:'beta',actor:support,now});
    const publish=async f=>{const d=await p.draft(f);await p.approve(f.id,d,approver,now);await p.publish(f.id,publisher,now);};
    const first=await fixture(1,now),second=await fixture(2,now),third=await fixture(3,now);
    await publish(first);
    const oldGrant=await store.newGrant(await store.current('beta','private',0,now,'customer'),'p0.zip',await store.device(await sha256(token),now),now);
    const oldPath=join(dir,'old.sqlite');
    await backup(db.db,oldPath);
    const oldPin=await checkpoint(store);
    stale=new LocalD1(oldPath,false);
    const staleStore=new SqlStore(stale),staleObjects=await copyObjects(staleStore,bucket);
    // Demonstrate the danger: the historical snapshot by itself resurrects
    // the grant and device, even with intact SQLite constraints.
    assert.ok(await staleStore.device(await sha256(token),now));
    assert.ok(await staleStore.grant(oldGrant.id,await sha256(oldGrant.secret),'private',now));
    assert.equal((await staleStore.current('beta','private',0,now,'customer')).id,first.id);
    // The newer state supersedes old catalog, revokes device and withdraws
    // latest release. No fallback to the older published version is allowed.
    const lower=await p.draft(second);await p.approve(second.id,lower,approver,now);
    await publish(third);
    await p.revokeDevice('revoked',support,now);
    await p.withdraw(third.id,publisher,now);
    // Assume all writes fenced here. This pin belongs to the authoritative
    // source and is held outside both restored metadata and object storage.
    const latestPin=await checkpoint(store);
    assert.notEqual(oldPin,latestPin);
    await assert.rejects(verifyRestore(staleStore,staleObjects,latestPin),/latest independently pinned/);
    await assert.rejects(verifyRestore(staleStore,staleObjects,''),/match/);
    // Copy the latest independently retained metadata & objects to NEW targets.
    const latestPath=join(dir,'latest.sqlite');
    await backup(db.db,latestPath);
    restored=new LocalD1(latestPath,false);
    const recoveredStore=new SqlStore(restored),recoveredObjects=await copyObjects(recoveredStore,bucket);
    await assert.rejects(verifyRestore(recoveredStore,recoveredObjects,oldPin),/latest independently pinned/);
    const missing=await copyObjects(recoveredStore,bucket);
    missing.breakObject(keyFor((await recoveredStore.all('SELECT sha FROM blobs ORDER BY sha'))[0].sha));
    await assert.rejects(verifyRestore(recoveredStore,missing,latestPin),/object unavailable/);
    await verifyRestore(recoveredStore,recoveredObjects,latestPin);
    // Only after successful verification (and still in isolation) open the
    // actual read gateway and confirm the security semantics on HTTP routes.
    const gateway=createGateway({store:recoveredStore,objects:new R2Objects(recoveredObjects),origin,now:()=>now,remoteIdentity:()=> 'recovery-test'});
    const check=t=>gateway(new Request(origin+'/v1/private/check',{method:'POST',headers:{Authorization:'Bearer '+t,'Content-Type':'application/json'},body:'{}'}));
    assert.equal((await check(token)).status,401);
    const response=await check(other);assert.equal(response.status,200);assert.equal((await response.json()).state,'no_eligible_release');
    const denied=await gateway(new Request(origin+'/v1/private/download/'+oldGrant.id,{headers:{Authorization:'Bearer '+oldGrant.secret,Range:'bytes=0-3'}}));
    assert.equal(denied.status,404);
    assert.equal((await recoveredStore.one("SELECT version FROM channel_heads WHERE channel='beta' AND visibility='private'")).version,3);
    const recoveredPublisher=new TestPublisher(recoveredStore,recoveredObjects,verifyFixture,'isolated-test');
    await assert.rejects(recoveredPublisher.publish(second.id,publisher,now),/stale catalog version/);
    assert.equal((await recoveredStore.one('SELECT state FROM releases WHERE id=?',third.id)).state,'withdrawn');
    assert.equal((await recoveredStore.one('SELECT active FROM devices WHERE id=?','revoked')).active,0);
  }finally{stale?.db.close();restored?.db.close();db.db.close();await rm(dir,{recursive:true,force:true});}
});
