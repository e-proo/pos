// Local private Beta bootstrap ONLY. Signs the independently identified
// exact branded initial manager for a fresh pilot under the owner's verified root. Never
// publishes, signs a target update, or changes an installed trust root.
import {createHash,createPrivateKey,createPublicKey,sign,verify} from 'node:crypto';
import {readFile,lstat,mkdtemp,writeFile,copyFile,rename,rm} from 'node:fs/promises';
import {readFileSync} from 'node:fs';
import {join,dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {execFileSync} from 'node:child_process';
const here=dirname(fileURLToPath(import.meta.url)),deployment=resolve(here,'../../deployment');
const sha=b=>createHash('sha256').update(b).digest('hex');
const canonical=v=>Array.isArray(v)?'['+v.map(canonical).join(',')+']':v!==null&&typeof v==='object'?'{'+Object.keys(v).sort().map(k=>JSON.stringify(k)+':'+canonical(v[k])).join(',')+'}':JSON.stringify(v);
const hex=s=>typeof s==='string'&&/^[a-f0-9]{64}$/.test(s);
export const REVIEWED_INITIAL=Object.freeze({commit:'69ef5f26922b95f642e0c2c3403778cb3f3704cb',version:'3.2.0',archive_sha256:'2fd2a77fd0a4a730186e8efe7f3311673fa87957754bc65995f5b856d7f005b1',manifest_sha256:'e50e1094e579c7706bbf0979b0877e91aded76db396e985ae24e915420e31751',archive_bytes:198708});
const runtimeMin={apache:'2.4.72',php:'8.4.29',mariadb:'11.8.9',vc:'14.52.37025.0'},runtimeMax={...runtimeMin,vc:'14.99.99999.0'};
const schema=20261224030000;
const metaPrefix='POS-UPDATE-METADATA-v1\n',approvalPrefix='POS-OWNER-BETA-LOCAL-BOOTSTRAP-v1\n';

function fail(message){throw Error(message);}
async function readRegular(path,limit){const s=await lstat(path);if(!s.isFile()||s.isSymbolicLink()||s.size<1||s.size>limit)fail('Unsafe input file.');const b=await readFile(path);if(b.length!==s.size)fail('Input changed while reading.');return b;}
function pemIdentity(pem){const key=createPublicKey(pem);const normalized=key.export({type:'spki',format:'pem'}).toString();if(![3072,4096].includes(key.asymmetricKeyDetails?.modulusLength)||key.asymmetricKeyType!=='rsa'||pem.toString().replace(/\r\n?/g,'\n').trim()!==normalized.trim())fail('Unexpected public key format.');return {id:sha(normalized),key};}
async function unlock(custody,role,pass,expectedId){
  if(!Buffer.isBuffer(pass)||pass.length<16||pass.length>128||pass.some(b=>b<32||b===127))fail('Invalid local passphrase.');
  const dir=join(custody,role);const d=await lstat(dir);if(!d.isDirectory()||d.isSymbolicLink())fail('Unsafe role directory.');
  const file=await readRegular(join(dir,'private.pem'),65536);
  try{
    if(!file.subarray(0,37).toString().startsWith('-----BEGIN ENCRYPTED PRIVATE KEY-----'))fail('Encrypted private key required.');
    let key;try{key=createPrivateKey({key:file,format:'pem',passphrase:pass});}catch{fail('Encrypted '+role+' key could not be unlocked.');}
    const pub=createPublicKey(key).export({type:'spki',format:'pem'});
    if(pemIdentity(pub).id!==expectedId)fail('Unexpected '+role+' key identity.');
    if(pemIdentity(await readRegular(join(dir,'public.pem'),8192)).id!==expectedId)fail('Public role identity differs.');
    return key;
  }finally{file.fill(0);}
}
function envelope(payload,key,keyId,prefix){
  const bytes=Buffer.from(canonical(payload)),message=Buffer.concat([Buffer.from(prefix),bytes]),sig=sign('sha256',message,key);
  if(!verify('sha256',message,createPublicKey(key),sig))fail('Local signature verification failed.');
  return Buffer.from(canonical({payload:bytes.toString('base64'),signatures:[{alg:'rsa-pkcs1-sha256',key_id:keyId,sig:sig.toString('base64')}]}));
}
const PHP_READ_ROOT=String.raw`require $argv[1]; $raw=PosUpdateTrust::read($argv[2]); $s=PosUpdateTrust::bootstrap($raw,$argv[3],'beta',time()); echo json_encode(['state'=>$s,'metadata'=>PosUpdateTrust::payload($raw)],JSON_THROW_ON_ERROR);`;
const PHP_VERIFY_BOOTSTRAP=String.raw`require $argv[1];require $argv[2];$r=PosUpdateTrust::read($argv[3]);$c=PosUpdateTrust::read($argv[5].'/catalog.json');$p=PosUpdateTrust::read($argv[5].'/package.json');$s=PosUpdateTrust::bootstrap($r,$argv[4],'beta',time());$s=PosUpdateTrust::acceptCatalog($r,$c,$s,time())['state'];$v=PosUpdateTrust::authorizePackage($r,$c,$p,$s,json_decode($argv[6],true,16,JSON_THROW_ON_ERROR),'manager',time());$m=PosManagerRelease::verifyBound($argv[5].'/release.zip',$argv[5].'/manifest.json',$v['package']);echo json_encode(['id'=>$m['id'],'sequence'=>$m['sequence'],'archive_sha256'=>$m['archive_sha256']],JSON_THROW_ON_ERROR);`;
function phpPublic(php,code,args){try{return JSON.parse(execFileSync(php,['-r',code,...args],{encoding:'utf8',timeout:120000,stdio:['ignore','pipe','pipe']}));}catch{fail('Independent PHP public trust verification failed.');}}

export async function makeInitialDelivery({php,publicDir,custodyDir,baselineDir,outputDir,rootPin,ownerPin,passphrases,confirm=false},expected=REVIEWED_INITIAL){
  if(!confirm||!hex(rootPin)||!hex(ownerPin))fail('Explicit private Beta bootstrap and independently supplied pins required.');
  const out=resolve(outputDir),parent=await lstat(dirname(out));if(!parent.isDirectory()||parent.isSymbolicLink())fail('Output parent unsafe.');
  try{await lstat(out);fail('Output already exists.');}catch(e){if(e.code!=='ENOENT')throw e;}
  const rootPath=join(publicDir,'root.json'),root=await readRegular(rootPath,4*1024*1024);
  if(sha(root)!==rootPin)fail('Owner root pin mismatch.');
  const rootInfo=phpPublic(php,PHP_READ_ROOT,[join(deployment,'PosUpdateTrust.php'),rootPath,rootPin]),m=rootInfo.metadata;
  if(m.domain!=='beta'||m.version!==1||m.roles.catalog.threshold!==1||m.roles.package.threshold!==1)fail('Expected independent initial private Beta root.');
  const catalogId=m.roles.catalog.keyids[0],packageId=m.roles.package.keyids[0];
  if([catalogId,packageId,m.roles.root.keyids[0]].includes(ownerPin))fail('Owner key must be independent of signing roles.');
  const owner=pemIdentity(await readRegular(join(publicDir,'owner.pem'),8192));if(owner.id!==ownerPin)fail('Owner public key pin mismatch.');
  const manifest=await readRegular(join(baselineDir,'manifest.json'),1024*1024);
  const archive=await readRegular(join(baselineDir,'release.zip'),1024*1024);
  if(sha(manifest)!==expected.manifest_sha256||sha(archive)!==expected.archive_sha256||archive.length!==expected.archive_bytes)fail('Initial manager differs from independently reviewed bytes.');
  const b=JSON.parse(manifest);
  if(b.kind!=='manager'||b.commit!==expected.commit||b.sequence!==1||b.version!==expected.version||b.id!==expected.version+'-'+expected.commit||b.archive_sha256!==sha(archive)||b.archive_bytes!==archive.length)fail('Exact fresh branded manager identity required.');
  const catalogKey=await unlock(custodyDir,'catalog',passphrases.catalog,catalogId);
  const packageKey=await unlock(custodyDir,'package',passphrases.package,packageId);
  const ownerKey=await unlock(custodyDir,'owner',passphrases.owner,ownerPin);
  const now=Math.floor(Date.now()/1000),expires=Math.min(m.expires_at,now+7*86400);
  if(expires<=now)fail('Root expired.');
  const decision={format:1,kind:'owner-beta-local-bootstrap',product:'pos',domain:'beta',commercial:false,scope:'initial_local_pilot_only',root_sha256:rootPin,owner_key_id:ownerPin,source_commit:b.commit,release_id:b.id,archive_sha256:sha(archive),manifest_sha256:sha(manifest),issued_at:now,expires_at:expires};
  const approval=envelope(decision,ownerKey,ownerPin,approvalPrefix);
  const compatibility={platform:'windows',architecture:'x64',manager_min:'0.0.0',manager_max:'0.0.0',runtime_min:runtimeMin,runtime_max:runtimeMax,schema_from_min:schema,schema_from_max:schema,schema_to:schema,migration:'none',from_sequence_min:0,from_sequence_max:0};
  const metadata={format:1,kind:'package',product:'pos',domain:'beta',root_version:1,issued_at:now,expires_at:expires,release_id:b.id,version:b.version,source_commit:b.commit,sequence:1,package_type:'manager',visibility:'private',approval_sha256:sha(approval),notes:'Initial owner private Beta pilot only; not commercially approved or eligible for portal publication.',archive_sha256:sha(archive),archive_bytes:archive.length,file_manifest_sha256:sha(manifest),compatibility};
  const pkg=envelope(metadata,packageKey,packageId,metaPrefix);
  const catalog=envelope({format:1,kind:'catalog',product:'pos',domain:'beta',root_version:1,version:1,issued_at:now,expires_at:expires,packages:[{release_id:b.id,package_type:'manager',sequence:1,visibility:'private',envelope_sha256:sha(pkg),archive_sha256:sha(archive),archive_bytes:archive.length}]},catalogKey,catalogId,metaPrefix);
  const tmp=await mkdtemp(join(dirname(out),'.beta-initial-'));
  try{
    const folder=join(tmp,'manager-1');await (await import('node:fs/promises')).mkdir(folder);
    for(const [name,data] of Object.entries({'manifest.json':manifest,'release.zip':archive,'package.json':pkg,'catalog.json':catalog}))await writeFile(join(folder,name),data,{flag:'wx'});
    await writeFile(join(tmp,'local-bootstrap-decision.json'),approval,{flag:'wx'});
    const installed={domain:'beta',platform:'windows',architecture:'x64',manager_version:'0.0.0',runtime_versions:runtimeMin,schema_version:schema,sequences:{application:1,manager:0,runtime:1,installer:1}};
    const verified=phpPublic(php,PHP_VERIFY_BOOTSTRAP,[join(deployment,'PosUpdateTrust.php'),join(deployment,'PosManagerRelease.php'),rootPath,rootPin,folder,JSON.stringify(installed)]);
    if(verified.id!==b.id||verified.sequence!==1||verified.archive_sha256!==sha(archive))fail('Initial package verification mismatch.');
    if(sha(await readRegular(rootPath,4*1024*1024))!==rootPin)fail('Root file changed.');
    const result={state:'owner_beta_initial_delivery_ready',commercial:false,portal_approval:false,root_sha256:rootPin,release_id:b.id,archive_sha256:sha(archive),manifest_sha256:sha(manifest),catalog_sha256:sha(catalog),package_sha256:sha(pkg),local_approval_sha256:sha(approval),expires_at:expires};
    await writeFile(join(tmp,'BOOTSTRAP-PUBLIC.json'),JSON.stringify(result,null,2)+'\n',{flag:'wx'});
    // New directory, no merge or overwrite.
    try{await lstat(out);fail('Output appeared during creation.');}catch(e){if(e.code!=='ENOENT')throw e;}
    await rename(tmp,out);return result;
  }finally{await rm(tmp,{recursive:true,force:true});}
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
  let raw=null;let pass=null;
  try{
    const [php,publicDir,custodyDir,baselineDir,outputDir,rootPin,ownerPin,confirm,...extra]=process.argv.slice(2);
    if(!php||!publicDir||!custodyDir||!baselineDir||!outputDir||!rootPin||!ownerPin||confirm!=='--confirm-branded-initial-beta-pilot'||extra.length)fail('Explicit initial private Beta proof required.');
    raw=readFileSync(0);if(raw.length>400)fail('Passphrase input too long.');
    const lines=[];let start=0;for(let i=0;i<raw.length;i++)if(raw[i]===10){let end=i;if(end>start&&raw[end-1]===13)end--;lines.push(raw.subarray(start,end));start=i+1;}
    if(lines.length!==3||start!==raw.length)fail('Expected three locally entered passphrase lines.');
    pass={catalog:lines[0],package:lines[1],owner:lines[2]};
    console.log(JSON.stringify(await makeInitialDelivery({php,publicDir,custodyDir,baselineDir,outputDir,rootPin,ownerPin,passphrases:pass,confirm:true}),null,2));
  }catch(e){console.error('Owner Beta initial delivery not confirmed: '+e.message);process.exitCode=1;}
  finally{if(raw)raw.fill(0);pass=null;}
}
