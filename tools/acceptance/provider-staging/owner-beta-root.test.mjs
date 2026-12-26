import {test} from 'node:test';
import assert from 'node:assert/strict';
import {generateKeyPairSync} from 'node:crypto';
import {mkdtemp,readFile,writeFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {fileURLToPath} from 'node:url';
import {prepareOwnerBetaRoot,writeNewOwnerBetaRoot} from './owner-beta-root.mjs';
const exec=promisify(execFile),php=process.env.POS_TEST_PHP??'php';
const tool=fileURLToPath(new URL('../../../tools/deployment/pos-update-trust.php',import.meta.url));
const fixturePass='disposable-fixture-only-16chars';
const keys=Object.fromEntries(['root','catalog','package'].map(role=>[role,generateKeyPairSync('rsa',{modulusLength:3072})]));
const pem=key=>key.export({type:'spki',format:'pem'}).toString();
const publics=Object.fromEntries(Object.entries(keys).map(([role,k])=>[role,pem(k.publicKey)]));
test('owner root payload only accepts explicit Beta with distinct strong public roles',()=>{
  assert.throws(()=>prepareOwnerBetaRoot(publics),/Explicit/);
  assert.throws(()=>prepareOwnerBetaRoot({...publics,catalog:publics.root},{confirmPrivateBetaTrial:true}),/distinct/);
  assert.throws(()=>prepareOwnerBetaRoot({...publics,root:keys.root.privateKey.export({type:'pkcs8',format:'pem'}).toString()},{confirmPrivateBetaTrial:true}),/public SPKI/);
  assert.throws(()=>prepareOwnerBetaRoot({...publics,root:publics.root+publics.catalog},{confirmPrivateBetaTrial:true}),/trailing/);
  const weak=generateKeyPairSync('rsa',{modulusLength:2048});
  assert.throws(()=>prepareOwnerBetaRoot({...publics,root:pem(weak.publicKey)},{confirmPrivateBetaTrial:true}),/3072/);
  const actual=JSON.parse(prepareOwnerBetaRoot(publics,{confirmPrivateBetaTrial:true,now:1798300000}));
  assert.equal(actual.domain,'beta');assert.equal(actual.version,1);assert.equal(actual.expires_at-actual.issued_at,180*86400);
});
test('owner public root can be signed and bootstrapped by exact PHP trust verifier; wrong pin and same output denied',async()=>{
  const dir=await mkdtemp(join(tmpdir(),'pos-owner-root-fixture-'));
  try{
    const paths={};for(const [role,value] of Object.entries(publics)){paths[role]=join(dir,role+'.pem');await writeFile(paths[role],value,{flag:'wx'});}
    const payload=join(dir,'root-payload.json'),signed=join(dir,'root.json'),privateFile=join(dir,'fixture-root-key.pem');
    const summary=await writeNewOwnerBetaRoot(paths,payload,true);assert.equal(summary.state,'unsigned_beta_root_prepared');assert.equal(summary.commercial,false);
    await assert.rejects(writeNewOwnerBetaRoot(paths,payload,true),/EEXIST/);
    await writeFile(privateFile,keys.root.privateKey.export({type:'pkcs8',format:'pem',cipher:'aes-256-cbc',passphrase:fixturePass}),{flag:'wx',mode:0o600});
    const {stdout}=await exec(php,[tool,'sign',payload,signed,privateFile],{env:{...process.env,POS_UPDATE_SIGNING_PASSPHRASE:fixturePass}});
    const pin=JSON.parse(stdout).sha256;
    assert.match(pin,/^[0-9a-f]{64}$/);
    await assert.rejects(exec(php,[tool,'initialize',join(dir,'wrong'),signed,'0'.repeat(64),'beta']));
    await assert.rejects(exec(php,[tool,'initialize',join(dir,'stable'),signed,pin,'stable']));
    const result=await exec(php,[tool,'initialize',join(dir,'isolated-trust'),signed,pin,'beta']);
    assert.ok(JSON.parse(result.stdout));
    assert.ok(!(await readFile(payload,'utf8')).includes('PRIVATE KEY'));
  }finally{await rm(dir,{recursive:true,force:true});}
});
