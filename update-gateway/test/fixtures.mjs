import assert from 'node:assert/strict';
import {generateKeyPairSync,sign,verify} from 'node:crypto';
import {sha256} from '../core.mjs';
const {privateKey,publicKey}=generateKeyPairSync('rsa',{modulusLength:3072});
const keyId=await sha256(publicKey.export({type:'spki',format:'pem'}));
const canonical=v=>Array.isArray(v)?'['+v.map(canonical).join(',')+']':v&&typeof v==='object'?'{'+Object.keys(v).sort().map(k=>JSON.stringify(k)+':'+canonical(v[k])).join(',')+'}':JSON.stringify(v);
const envelope=m=>{const b=Buffer.from(canonical(m));return Buffer.from(canonical({payload:b.toString('base64'),signatures:[{alg:'rsa-pkcs1-sha256',key_id:keyId,sig:sign('sha256',b,privateKey).toString('base64')}]}));};
export async function verifyFixture(bytes,kind,domain,now){
  const v=JSON.parse(Buffer.from(bytes).toString('utf8'));const payload=Buffer.from(v.payload,'base64'),sig=v.signatures[0];
  assert.equal(sig.key_id,keyId);assert.ok(verify('sha256',payload,publicKey,Buffer.from(sig.sig,'base64')));
  const m=JSON.parse(payload);assert.equal(m.kind,kind);assert.equal(m.domain,domain);assert.ok(m.expires_at>now);return m;
}
export const builder={id:'build',role:'builder'},approver={id:'owner',role:'approver'},publisher={id:'release',role:'publisher'},support={id:'help',role:'support'};
export async function fixture(version,now,visibility='private',channel='beta',rollout=10000,archive=Buffer.from('PK fixture application bytes '+version)){
  const manifest=Buffer.from('{"files":["index.php"]}');
  const m={kind:'package',domain:channel,package_type:'application',sequence:version,release_id:'3.4.5-'+String(version).padStart(40,'0'),visibility,expires_at:now+3600,archive_sha256:await sha256(archive),archive_bytes:archive.length,file_manifest_sha256:await sha256(manifest)};
  const e=envelope(m),c=envelope({kind:'catalog',domain:channel,version,expires_at:now+3600,packages:[{release_id:m.release_id,package_type:m.package_type,sequence:version,visibility,envelope_sha256:await sha256(e),archive_sha256:m.archive_sha256,archive_bytes:m.archive_bytes}]});
  return {id:channel+'-'+version,channel,visibility,rollout,catalog:c,packages:[{envelope:e,manifest,archive}],actor:builder,now};
}
