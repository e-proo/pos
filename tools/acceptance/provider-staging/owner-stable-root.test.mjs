import {test} from 'node:test';
import assert from 'node:assert/strict';
import {generateKeyPairSync} from 'node:crypto';
import {mkdtemp,readFile,writeFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {custodyRoles,prepareStableRoot,writeNewStableRoot} from './owner-stable-root.mjs';

const keys=Object.fromEntries(custodyRoles.map(role=>[role,generateKeyPairSync('rsa',{modulusLength:3072})]));
const pem=key=>key.export({type:'spki',format:'pem'}).toString();
const publics=Object.fromEntries(Object.entries(keys).map(([role,k])=>[role,pem(k.publicKey)]));
test('Stable public blueprint enforces eight distinct custody roles and 2-of-3 root',()=>{
  assert.throws(()=>prepareStableRoot(publics),/Explicit/);
  assert.throws(()=>prepareStableRoot({...publics,owner:publics.reviewer},{confirmStableCustody:true}),/distinct/);
  assert.throws(()=>prepareStableRoot({...publics,'root-c':publics['root-a']},{confirmStableCustody:true}),/distinct/);
  const missing={...publics};delete missing['app-publisher'];
  assert.throws(()=>prepareStableRoot(missing,{confirmStableCustody:true}),/roles/);
  assert.throws(()=>prepareStableRoot({...publics,catalog:keys.catalog.privateKey.export({type:'pkcs8',format:'pem'}).toString()},{confirmStableCustody:true}),/public SPKI/);
  assert.throws(()=>prepareStableRoot({...publics,catalog:publics.catalog+publics.package},{confirmStableCustody:true}),/trailing/);
  const result=prepareStableRoot(publics,{confirmStableCustody:true,now:1798300000});
  const m=JSON.parse(result.payload);
  assert.equal(m.domain,'stable');assert.equal(m.version,1);assert.equal(m.expires_at-m.issued_at,365*86400);
  assert.equal(m.roles.root.threshold,2);assert.equal(m.roles.root.keyids.length,3);
  assert.equal(m.keys.length,5);assert.equal(Object.keys(result.public_key_ids).length,8);
  assert.equal(m.keys.some(k=>k.id===result.public_key_ids.owner||k.id===result.public_key_ids.reviewer||k.id===result.public_key_ids['app-publisher']),false);
});
test('Stable root blueprint is public only and cannot overwrite existing output',async()=>{
  const dir=await mkdtemp(join(tmpdir(),'pos-stable-public-fixture-'));
  try{
    for(const [role,value] of Object.entries(publics))await writeFile(join(dir,role+'.pem'),value,{flag:'wx'});
    const out=join(dir,'root-payload.json');
    const proof=await writeNewStableRoot(dir,out,true);
    assert.equal(proof.state,'unsigned_stable_root_prepared');assert.equal(proof.root_signed,false);assert.equal(proof.commercial_approved,false);
    await assert.rejects(writeNewStableRoot(dir,out,true),/EEXIST/);
    assert.ok(!(await readFile(out,'utf8')).includes('PRIVATE KEY'));
  }finally{await rm(dir,{recursive:true,force:true});}
});
