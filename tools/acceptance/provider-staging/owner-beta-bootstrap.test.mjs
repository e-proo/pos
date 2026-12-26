import test from 'node:test';
import assert from 'node:assert/strict';
import {generateKeyPairSync,createHash,sign} from 'node:crypto';
import {mkdtemp,readFile,writeFile,mkdir,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {execFileSync} from 'node:child_process';
import {prepareOwnerBetaRoot} from './owner-beta-root.mjs';
import {makeInitialDelivery,REVIEWED_INITIAL} from './owner-beta-bootstrap.mjs';
const php=process.env.POS_TEST_PHP??'php',deployment=resolve(dirname(fileURLToPath(import.meta.url)),'../../deployment');
const sha=b=>createHash('sha256').update(b).digest('hex');
const canonical=v=>Array.isArray(v)?'['+v.map(canonical).join(',')+']':v!==null&&typeof v==='object'?'{'+Object.keys(v).sort().map(k=>JSON.stringify(k)+':'+canonical(v[k])).join(',')+'}':JSON.stringify(v);
test('explicit local initial Beta bootstrap verifies real manager archive in exact PHP trust engine, wrong root/owner/payload/key and overwrite denied',async()=>{
 const dir=await mkdtemp(join(tmpdir(),'pos-beta-bootstrap-fixture-'));
 try{
  const custodyDir=join(dir,'custody'),publicDir=join(dir,'public'),build=join(dir,'build');for(const p of [custodyDir,publicDir,build])await mkdir(p);
  const pass=Buffer.from('fixture-only-long-passphrase');
  const publicKeys={},keys={};
  for(const role of ['root','catalog','package','owner']){
   const k=generateKeyPairSync('rsa',{modulusLength:3072});keys[role]=k;
   publicKeys[role]=k.publicKey.export({type:'spki',format:'pem'}).toString();await writeFile(join(publicDir,role+'.pem'),publicKeys[role]);
   await mkdir(join(custodyDir,role));
   await writeFile(join(custodyDir,role,'public.pem'),publicKeys[role]);
   await writeFile(join(custodyDir,role,'private.pem'),k.privateKey.export({type:'pkcs8',format:'pem',cipher:'aes-256-cbc',passphrase:pass}),{mode:0o600});
  }
  const rootPayload=Buffer.from(prepareOwnerBetaRoot({root:publicKeys.root,catalog:publicKeys.catalog,package:publicKeys.package},{confirmPrivateBetaTrial:true}));
  const root=Buffer.from(canonical({payload:rootPayload.toString('base64'),signatures:[{alg:'rsa-pkcs1-sha256',key_id:sha(publicKeys.root),sig:sign('sha256',Buffer.concat([Buffer.from('POS-UPDATE-METADATA-v1\n'),rootPayload]),keys.root.privateKey).toString('base64')}]}));
  await writeFile(join(publicDir,'root.json'),root);
  const fixtureCommit='a'.repeat(40);
  const m=JSON.parse(execFileSync(php,['-r','require $argv[1];echo json_encode(PosManagerRelease::build($argv[2],"1.0.0",$argv[3],1,$argv[4],time()));',join(deployment,'PosManagerRelease.php'),deployment,fixtureCommit,build],{encoding:'utf8'}));
  const expected={commit:fixtureCommit,archive_sha256:m.archive_sha256,manifest_sha256:m.manifest_sha256,archive_bytes:m.archive_bytes};
  const outputDir=join(dir,'new-delivery'),args={php,publicDir,custodyDir,baselineDir:m.directory,outputDir,rootPin:sha(root),ownerPin:sha(publicKeys.owner),passphrases:{catalog:pass,package:pass,owner:pass},confirm:true};
  await assert.rejects(makeInitialDelivery({...args,confirm:false},expected),/Explicit/);
  await assert.rejects(makeInitialDelivery({...args,rootPin:'0'.repeat(64)},expected),/root pin/);
  await assert.rejects(makeInitialDelivery({...args,ownerPin:sha(publicKeys.root)},expected),/independent/);
  await assert.rejects(makeInitialDelivery(args,REVIEWED_INITIAL),/reviewed bytes/);
  await assert.rejects(makeInitialDelivery({...args,passphrases:{...args.passphrases,package:Buffer.from('wrong-fixture-passphrase')}},expected),/could not be unlocked/);
  const result=await makeInitialDelivery(args,expected);
  assert.equal(result.state,'owner_beta_initial_delivery_ready');assert.equal(result.portal_approval,false);assert.equal(result.commercial,false);
  assert.equal(sha(await readFile(join(outputDir,'manager-1','release.zip'))),expected.archive_sha256);
  assert.equal(sha(await readFile(join(outputDir,'local-bootstrap-decision.json'))),result.local_approval_sha256);
  await assert.rejects(makeInitialDelivery(args,expected),/already exists/);
 }finally{await rm(dir,{recursive:true,force:true});}
});
