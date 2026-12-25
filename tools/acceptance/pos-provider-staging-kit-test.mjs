import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp,mkdir,readFile,readdir,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {prepareSyntheticStagingKit} from './pos-provider-staging-kit.mjs';
import {loadStagingBundle} from '../../update-gateway/provider-staging-cli.mjs';

test('synthetic staging kit is explicit, new-only, private beta fixture and no secrets or publication',async()=>{
  const tmp=await mkdtemp(join(tmpdir(),'pos-staging-kit-test-'));
  try{
    const output=join(tmp,'kit');
    await assert.rejects(prepareSyntheticStagingKit(output,'wrong'));assert.deepEqual(await readdir(tmp),[]);
    const checked=await prepareSyntheticStagingKit(output,'--confirm-synthetic-staging');
    assert.equal(checked.commercial,false);assert.equal(checked.resource_created,false);assert.equal(checked.field_acceptance,false);
    assert.equal(checked.fixture_customer,'stg-customer-test-1');assert.ok(checked.expires_at>Math.floor(Date.now()/1000));
    assert.deepEqual((await readdir(output)).sort(),['TEST-ONLY.json','archive-identity.json','pins.json','public-keys','reviewed-bundle'].sort());
    assert.deepEqual((await readdir(join(output,'public-keys'))).sort(),['beta-root.json','owner.pem','review.pem','stable-root.json'].sort());
    const bundle=await loadStagingBundle(join(output,'reviewed-bundle'));assert.equal(bundle.entries.length,1);
    const identity=JSON.parse(await readFile(join(output,'archive-identity.json'),'utf8'));assert.equal(identity.sha256,checked.archive_sha256);
    await assert.rejects(prepareSyntheticStagingKit(output,'--confirm-synthetic-staging'));
    const expired=join(tmp,'expired');await assert.rejects(prepareSyntheticStagingKit(expired,'--confirm-synthetic-staging',{now:()=>Math.floor(Date.now()/1000)+86400}));
    assert.deepEqual(await readdir(tmp),['kit']);
  }finally{await rm(tmp,{recursive:true,force:true});}
});
