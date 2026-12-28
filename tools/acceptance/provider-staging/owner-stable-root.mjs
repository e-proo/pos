// Public Stable root blueprint only. This helper does not sign, generate
// private keys, create trust on customer devices or authorize publication.
import {createHash,createPublicKey} from 'node:crypto';
import {readFile,lstat,writeFile} from 'node:fs/promises';
import {resolve,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';

export const custodyRoles=Object.freeze(['root-a','root-b','root-c','catalog','package','reviewer','owner','app-publisher']);
const trustRoles=custodyRoles.slice(0,5);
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

export function prepareStableRoot(publicKeys,{now=Math.floor(Date.now()/1000),confirmStableCustody=false}={}){
  if(!confirmStableCustody||!Number.isSafeInteger(now)||now<1||now>Number.MAX_SAFE_INTEGER-365*86400)throw Error('Explicit Stable custody and valid current clock required.');
  if(!publicKeys||Object.keys(publicKeys).sort().join(',')!==custodyRoles.slice().sort().join(','))throw Error('Exact independent Stable custody roles required.');
  const all=Object.fromEntries(custodyRoles.map(role=>[role,publicIdentity(publicKeys[role])]));
  if(new Set(Object.values(all).map(k=>k.id)).size!==custodyRoles.length)throw Error('All eight custody roles must have distinct public key identities.');
  const ids=Object.fromEntries(custodyRoles.map(role=>[role,all[role].id]));
  const payload=canonical({
    format:1,kind:'root',product:'pos',domain:'stable',version:1,issued_at:now,expires_at:now+365*86400,
    keys:trustRoles.map(role=>all[role]),
    roles:{root:{keyids:trustRoles.slice(0,3).map(role=>ids[role]),threshold:2},catalog:{keyids:[ids.catalog],threshold:1},package:{keyids:[ids.package],threshold:1}}
  });
  return {payload,public_key_ids:ids};
}

export async function writeNewStableRoot(directory,output,confirmStableCustody){
  const base=resolve(directory),baseInfo=await lstat(base);
  if(!baseInfo.isDirectory()||baseInfo.isSymbolicLink())throw Error('Dedicated public directory required.');
  const entries=[];
  for(const role of custodyRoles){
    const path=resolve(base,role+'.pem'),info=await lstat(path);
    if(!info.isFile()||info.isSymbolicLink()||info.size>8192)throw Error('Unsafe public key file.');
    entries.push([role,await readFile(path,'utf8')]);
  }
  const result=prepareStableRoot(Object.fromEntries(entries),{confirmStableCustody});
  const out=resolve(output),parent=await lstat(dirname(out));
  if(!parent.isDirectory()||parent.isSymbolicLink())throw Error('Dedicated output parent required.');
  await writeFile(out,result.payload,{flag:'wx',mode:0o600});
  const m=JSON.parse(result.payload);
  return {state:'unsigned_stable_root_prepared',commercial_approved:false,root_signed:false,sha256:sha(result.payload),expires_at:m.expires_at,public_key_ids:result.public_key_ids};
}

if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
  try{
    const [publicDir,output,confirm,...extra]=process.argv.slice(2);
    if(!publicDir||!output||confirm!=='--confirm-stable-custody'||extra.length)throw Error('Usage: owner-stable-root.mjs PUBLIC_DIRECTORY NEW_ROOT_PAYLOAD --confirm-stable-custody');
    console.log(JSON.stringify(await writeNewStableRoot(publicDir,output,true),null,2));
  }catch(e){console.error(e.message);process.exitCode=1;}
}
