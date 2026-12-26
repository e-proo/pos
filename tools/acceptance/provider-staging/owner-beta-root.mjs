// Prepare ONLY an unsigned public root for the owner's independent,
// non-commercial Beta field pilot. Never reads private keys/passphrases,
// creates a trusted installation, publishes or contacts Cloudflare.
import {createHash,createPublicKey} from 'node:crypto';
import {readFile,lstat,writeFile} from 'node:fs/promises';
import {resolve,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';

const roles=['root','catalog','package'];
const canonical=value=>Array.isArray(value)?'['+value.map(canonical).join(',')+']':
  value!==null&&typeof value==='object'?'{'+Object.keys(value).sort().map(k=>JSON.stringify(k)+':'+canonical(value[k])).join(',')+'}':JSON.stringify(value);
const sha=bytes=>createHash('sha256').update(bytes).digest('hex');

function publicIdentity(input){
  if(typeof input!=='string'||Buffer.byteLength(input)>8192||!input.startsWith('-----BEGIN PUBLIC KEY-----'))throw Error('Only public SPKI PEM is accepted.');
  const key=createPublicKey(input);
  if(key.asymmetricKeyType!=='rsa'||![3072,4096].includes(key.asymmetricKeyDetails.modulusLength))throw Error('RSA 3072 or 4096 required.');
  const pem=key.export({format:'pem',type:'spki'}).toString();
  if(input.replace(/\r\n?/g,'\n').trim()!==pem.trim())throw Error('Unexpected trailing or noncanonical PEM material.');
  return {id:sha(pem),pem};
}

export function prepareOwnerBetaRoot(publicKeys,{now=Math.floor(Date.now()/1000),confirmPrivateBetaTrial=false}={}){
  if(!confirmPrivateBetaTrial||!Number.isSafeInteger(now)||now<1||now>Number.MAX_SAFE_INTEGER-180*86400)throw Error('Explicit private Beta trial and valid current clock required.');
  if(Object.keys(publicKeys).sort().join(',')!==roles.slice().sort().join(','))throw Error('Exact root/catalog/package public keys required.');
  const keys=roles.map(role=>publicIdentity(publicKeys[role]));
  if(new Set(keys.map(k=>k.id)).size!==roles.length)throw Error('Root, catalog and package keys must be distinct.');
  const metadata={
    format:1,kind:'root',product:'pos',domain:'beta',version:1,issued_at:now,expires_at:now+180*86400,
    keys,roles:Object.fromEntries(roles.map((role,i)=>[role,{keyids:[keys[i].id],threshold:1}]))
  };
  return canonical(metadata);
}

export async function writeNewOwnerBetaRoot(paths,output,confirmPrivateBetaTrial){
  const entries=[];
  for(const role of roles){
    const path=resolve(paths[role]),info=await lstat(path);
    if(!info.isFile()||info.isSymbolicLink()||info.size>8192)throw Error('Public key file is unsafe.');
    entries.push([role,await readFile(path,'utf8')]);
  }
  const payload=prepareOwnerBetaRoot(Object.fromEntries(entries),{confirmPrivateBetaTrial});
  const out=resolve(output),parent=await lstat(dirname(out));
  if(!parent.isDirectory()||parent.isSymbolicLink())throw Error('Dedicated output parent required.');
  await writeFile(out,payload,{flag:'wx',mode:0o600});
  const m=JSON.parse(payload);
  return {state:'unsigned_beta_root_prepared',commercial:false,sha256:sha(payload),expires_at:m.expires_at,public_key_ids:Object.fromEntries(roles.map(role=>[role,m.roles[role].keyids[0]]))};
}

if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
  try{
    const [root,catalog,pkg,output,confirm,...extra]=process.argv.slice(2);
    if(!root||!catalog||!pkg||!output||confirm!=='--confirm-private-beta-trial'||extra.length)throw Error('Usage: owner-beta-root.mjs ROOT_PUBLIC CATALOG_PUBLIC PACKAGE_PUBLIC NEW_ROOT_PAYLOAD --confirm-private-beta-trial');
    console.log(JSON.stringify(await writeNewOwnerBetaRoot({root,catalog,package:pkg},output,true),null,2));
  }catch(e){console.error(e.message);process.exitCode=1;}
}
