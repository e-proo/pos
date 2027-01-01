import {createHash,createPrivateKey,createPublicKey,sign,verify} from 'node:crypto';
import {readFile,lstat,mkdir,mkdtemp,rename,writeFile,copyFile,rm} from 'node:fs/promises';
import {loadPlan} from './ReleasePlan.mjs';
import {readFileSync} from 'node:fs';import {join,dirname,resolve} from 'node:path';import {fileURLToPath} from 'node:url';import {execFileSync} from 'node:child_process';
const here=dirname(fileURLToPath(import.meta.url)),src=join(here,'tools','deployment');
const sha=b=>createHash('sha256').update(b).digest('hex'),canon=v=>Array.isArray(v)?'['+v.map(canon).join(',')+']':v!==null&&typeof v==='object'?'{'+Object.keys(v).sort().map(k=>JSON.stringify(k)+':'+canon(v[k])).join(',')+'}':JSON.stringify(v);
const fail=m=>{throw Error(m)},hex=/^[a-f0-9]{64}$/;
const betaPins={root:'a0da20230aa62ad02f08c9ac1dedc50b7f49c27f7a4047475e7d5e11e15060e4',reviewer:'86c6b4a1e0aca3adeedcffad6f54e576aae63b97adbfd5e3d52b9356ce97f815',owner:'282d9ef0fcaa0ce55496774f9cb672225a5b6dbefc267ed8d358cdff980a5657',package:'9a191ca7a9c93304a80c32142f0497d1eb3841fcf0763ce395830e1b9d3c1a8f',catalog:'83c2bda58a325b6a4fd81eede139dd6f300667d78243bcfff5855971ffcf1042'};
const plan=await loadPlan();
const runtime={apache:'2.4.72',mariadb:'11.8.9',php:'8.4.29',vc:'14.52.37025.0'},schema=plan.schema_from_min,targetSchema=plan.schema_to;
async function regular(path,max=100*1024*1024){const s=await lstat(path);if(!s.isFile()||s.isSymbolicLink()||s.size<1||s.size>max)fail('Unsafe or missing exact input.');const b=await readFile(path);if(b.length!==s.size)fail('Input changed during verification.');return b;}
async function expect(path,digest,max){const b=await regular(path,max);if(sha(b)!==digest)fail('Unexpected exact input digest: '+path);return b;}
async function unlock(role,keys,pub,pass,p){
 const kdir=join(keys,role),d=await lstat(kdir);if(!d.isDirectory()||d.isSymbolicLink())fail('Unsafe custody role directory.');
 const pem=await expect(join(pub,role+'.pem'),p,8192);await expect(join(kdir,'public.pem'),p,8192);
 const enc=await regular(join(kdir,'private.pem'),65536);
 try{if(!enc.subarray(0,60).toString().startsWith('-----BEGIN ENCRYPTED PRIVATE KEY-----'))fail('Encrypted signing key required.');let key;try{key=createPrivateKey({key:enc,format:'pem',passphrase:pass});}catch{fail('Cannot unlock '+role+' role.');}if(!Buffer.from(createPublicKey(key).export({type:'spki',format:'pem'})).equals(pem))fail('Independent role identity differs.');return key;}finally{enc.fill(0);}
}
function reviewSign(record,key,id){const b=Buffer.from(canon(record)),msg=Buffer.concat([Buffer.from('POS-PUBLISHER-REVIEW-v1:'+record.kind+'\n'),b]),sig=sign('sha256',msg,key);if(!verify('sha256',msg,createPublicKey(key),sig))fail('Review signature self-check failed.');return Buffer.from(canon({key_id:id,payload:b.toString('base64'),signature:sig.toString('base64')}));}
function metadataSign(record,key,id){const b=Buffer.from(canon(record)),msg=Buffer.concat([Buffer.from('POS-UPDATE-METADATA-v1\n'),b]),sig=sign('sha256',msg,key);if(!verify('sha256',msg,createPublicKey(key),sig))fail('Transport signature self-check failed.');return Buffer.from(canon({payload:b.toString('base64'),signatures:[{alg:'rsa-pkcs1-sha256',key_id:id,sig:sig.toString('base64')}]}));}
function phpJson(php,ini,script,args){try{return JSON.parse(execFileSync(php,['-c',ini,join(src,script),...args],{encoding:'utf8',timeout:180000,stdio:['ignore','pipe','pipe']}));}catch(e){fail('Independent verifier rejected '+script+': '+String(e.stderr||'').trim().slice(0,350));}}
async function absent(path){try{await lstat(path);fail('Output exists; no overwrite.');}catch(e){if(e.code!=='ENOENT')throw e;}}
const stablePins={root:'c1d510796613f9c0ae7a60cc538605d4f802ff2cad690f3be3d23b42448bc677',reviewer:'86c6b4a1e0aca3adeedcffad6f54e576aae63b97adbfd5e3d52b9356ce97f815',owner:'282d9ef0fcaa0ce55496774f9cb672225a5b6dbefc267ed8d358cdff980a5657',package:'51128d66bbb8ea5032577e0c14554b2292b4c488b42c4802e1aedb13a8eb4cdd',catalog:'af44bba94a97ce649b0033452f7d35e7738178d1f31bdab33ef861ce5dcd9fce'};
const {source:commit,version,sequence,catalog}=plan,releaseId=version+'-'+commit;
const unwrap=b=>JSON.parse(Buffer.from(JSON.parse(b).payload,'base64').toString('utf8'));
const betaSeat='stg-pilot-fbb0a9a3055a464a',stableSeat='cashier-7050-01';
const names=['release.zip','manifest.json','build-evidence.json','sbom.cdx.json'];
async function getBuild(build,artifact,ciPins){
 await expect(artifact,ciPins.artifact.sha256);
 const m=JSON.parse(await expect(join(build,'manifest.json'),ciPins.manifestSha256));
 const e=JSON.parse(await expect(join(build,'build-evidence.json'),ciPins.buildEvidenceSha256));
 await expect(join(build,'release.zip'),ciPins.archiveSha256);
 await expect(join(build,'sbom.cdx.json'),ciPins.sbomSha256);
 if(m.id!==releaseId||m.commit!==commit||m.sequence!==sequence||e.source_commit!==commit||e.sequence!==sequence||e.version!==version)fail('Exact application candidate identity differs.');
}
export async function signApplication({mode,php,ini,stableKeys,stablePub,betaKeys,betaPub,artifact,build,betaSigned,observation,out,passes,confirm=false},identities={beta:betaPins,stable:stablePins}){
 if(!confirm||!['beta','stable'].includes(mode))fail('Explicit private update authorization required.');
 await absent(out);
 const ciPins=JSON.parse(await regular(join(here,'CI-PINS.json'),65536)),now=Math.floor(Date.now()/1000);
 if(ciPins.source!==commit||ciPins.artifact.name!=='pos-unsigned-candidate-'+commit||ciPins.artifact.expires_at<now+900)fail('Exact CI candidate unavailable or expired.');
 await getBuild(build,artifact,ciPins);
 const p=identities[mode],rootDir=mode==='beta'?betaPub:stablePub,root=await expect(join(rootDir,'root.json'),p.root,1048576);
 const scope={mode:'pilot',customers:[mode==='beta'?betaSeat:stableSeat]},keys={};
 for(const role of (mode==='beta'?['reviewer','owner','package','catalog']:['owner','package','catalog'])){
   const independent=['reviewer','owner'].includes(role)||mode==='stable';
   keys[role]=await unlock(role,independent?stableKeys:betaKeys,independent?stablePub:betaPub,passes[role],p[role]);
 }
 let expires=Math.min(now+86400,ciPins.artifact.expires_at),ci,dec,proof=null,obsRaw=null,betaReceipt=null;
 const cp={platform:'windows',architecture:'x64',manager_min:'3.3.2',manager_max:'3.3.2',runtime_min:runtime,runtime_max:runtime,schema_from_min:schema,schema_from_max:plan.schema_from_max,schema_to:targetSchema,migration:plan.migration,from_sequence_min:plan.from_sequence_min,from_sequence_max:plan.from_sequence_max};
 const pubArgs=[join(stablePub,'reviewer.pem'),p.reviewer,join(stablePub,'owner.pem'),p.owner];
 if(mode==='beta'){
  const evidence=JSON.parse(await regular(join(here,'CI-EVIDENCE.json'),65536));
  if(evidence.commit!==commit||canon(evidence.artifact)!==canon(ciPins.artifact))fail('Prepared CI evidence differs.');
  if(evidence.format===2){
   if(ciPins.format!==2||canon(evidence.scoped)!==canon(ciPins.scoped)||evidence.verified_at>now+60||evidence.verified_at<now-172800)fail('Scoped CI evidence stale or differs.');
   ci=reviewSign(evidence,keys.reviewer,p.reviewer);
  }else{
   if(evidence.format!==1||canon(evidence.checks)!==canon(ciPins.checks))fail('Exact full CI evidence differs.');
   ci=reviewSign({format:1,kind:'pos-ci-evidence',repository:'e-proo/pos',branch:'pos/development',commit,verified_at:now,artifact:ciPins.artifact,checks:ciPins.checks},keys.reviewer,p.reviewer);
  }
  dec={format:1,kind:'pos-owner-decision',source_commit:commit,domain:mode,root_version:1,issued_at:now,expires_at:expires,visibility:'private',rollout:scope,beta_acceptance_sha256:null,ci_sha256:sha(ci),archive_sha256:ciPins.archiveSha256,file_manifest_sha256:ciPins.manifestSha256,build_evidence_sha256:ciPins.buildEvidenceSha256,sbom_sha256:ciPins.sbomSha256,compatibility:cp,notes:'Private owner Beta only; signed application compatibility and backup required. No runtime or manager changes.'};
 }else{
  obsRaw=await regular(observation,65536);const obs=JSON.parse(obsRaw);
  betaReceipt=JSON.parse(await regular(join(betaSigned,'BETA-PUBLIC.json'),16384));
  const bb=join(betaSigned,'bundle'),prior=join(bb,'p0'),cat=await expect(join(bb,'catalog.json'),betaReceipt.catalog_sha256,1048576);
  const remote=obs.remote;
  if(obs.state!=='actual_beta_application_accepted'||obs.commercial!==false||obs.source_commit!==commit||obs.application_sequence!==sequence||obs.manager_sequence!==4||obs.schema_version!==targetSchema||obs.app_manifest!==ciPins.manifestSha256||obs.app_envelope!==betaReceipt.envelope_sha256||!obs.http_ready||!obs.backup_verified||!obs.backup_hash_verified||!hex.test(obs.backup_sha256)||!obs.owner_confirmed||canon(obs.runtime)!==canon(runtime)||!Number.isSafeInteger(obs.observed_at)||obs.observed_at>now||obs.observed_at<now-3600||remote?.state!=='exact_application_beta_download_verified'||remote.catalog_sha256!==betaReceipt.catalog_sha256||remote.envelope_sha256!==betaReceipt.envelope_sha256||remote.download_count<1||remote.stable_preserved!==true)fail('Exact actual installed Beta acceptance differs.');
  await expect(join(betaPub,'root.json'),identities.beta.root,1048576);
  ci=await expect(join(prior,'ci.json'),betaReceipt.ci_sha256,65536);
  await expect(join(prior,'artifact.zip'),ciPins.artifact.sha256);
  const betaVerified=phpJson(php,ini,'pos-verify-publication.php',[join(prior,'ci.json'),join(prior,'decision.json'),'-',...pubArgs,join(prior,'artifact.zip'),build,join(betaPub,'root.json'),identities.beta.root,join(bb,'catalog.json'),join(prior,'package.json'),String(now)]);
  if(betaVerified.package.release_id!==releaseId||betaVerified.envelope_sha256!==obs.app_envelope||betaVerified.catalog_sha256!==betaReceipt.catalog_sha256||canon(betaVerified.package.compatibility)!==canon(cp)||canon(betaVerified.rollout)!==canon({mode:'pilot',customers:[betaSeat]}))fail('Beta identity verification differs.');
  expires=Math.min(expires,unwrap(cat).expires_at,remote.beta_expires);
  if(expires<now+900)fail('Beta release expiry too close for safe promotion.');
  proof=reviewSign({format:1,kind:'pos-beta-acceptance',source_commit:commit,archive_sha256:ciPins.archiveSha256,artifact_sha256:ciPins.artifact.sha256,beta_release_id:releaseId,ci_sha256:sha(ci),accepted_at:now,result_sha256:sha(obsRaw)},keys.owner,p.owner);
  dec={...unwrap(await regular(join(prior,'decision.json'),65536)),domain:mode,issued_at:now,expires_at:expires,rollout:scope,beta_acceptance_sha256:sha(proof),notes:'Same exact accepted Beta bytes, one private supervised cashier; verified backup and application update. No public/commercial distribution.'};
 }
 const ds=reviewSign(dec,keys.owner,p.owner),temp=await mkdtemp(join(dirname(out),'.pos-app-release-'));
 try{
  const bundle=join(temp,'bundle'),entry=join(bundle,'p0');await mkdir(entry,{recursive:true});
  for(const n of names){await copyFile(join(build,n),join(entry,n));if(sha(await regular(join(build,n)))!==sha(await regular(join(entry,n))))fail('Payload copy changed.');}
  await copyFile(artifact,join(entry,'artifact.zip'));await expect(join(entry,'artifact.zip'),ciPins.artifact.sha256);
  await writeFile(join(entry,'ci.json'),ci,{flag:'wx'});await writeFile(join(entry,'decision.json'),ds,{flag:'wx'});
  if(proof)await writeFile(join(entry,'beta-proof.json'),proof,{flag:'wx'});
  const args=[join(entry,'ci.json'),join(entry,'decision.json'),proof?join(entry,'beta-proof.json'):'-',...pubArgs,join(entry,'artifact.zip'),build];
  const r=phpJson(php,ini,'pos-publisher-review.php',['authorize',...args]);
  if(r.package.release_id!==releaseId||r.package.sequence!==sequence||r.package.domain!==mode||r.package.visibility!=='private'||canon(r.package.compatibility)!==canon(cp)||canon(r.rollout)!==canon(scope))fail('Independent app authorization differs.');
  const env=metadataSign(r.package,keys.package,p.package);await writeFile(join(entry,'package.json'),env,{flag:'wx'});
  const cat=metadataSign({format:1,kind:'catalog',product:'pos',domain:mode,version:catalog,root_version:1,issued_at:now,expires_at:expires,packages:[{release_id:releaseId,package_type:'application',sequence,visibility:'private',archive_sha256:r.package.archive_sha256,archive_bytes:r.package.archive_bytes,envelope_sha256:sha(env)}]},keys.catalog,p.catalog);
  await writeFile(join(bundle,'catalog.json'),cat,{flag:'wx'});
  const v=phpJson(php,ini,'pos-verify-publication.php',[...args,join(rootDir,'root.json'),p.root,join(bundle,'catalog.json'),join(entry,'package.json'),String(now)]);
  if(v.catalog_sha256!==sha(cat)||v.envelope_sha256!==sha(env)||v.package.release_id!==releaseId||canon(v.rollout)!==canon(scope)||(mode==='stable'&&v.beta?.result_sha256!==sha(obsRaw)))fail('Independent signed catalog verification differs.');
  const receipt={state:'private_'+mode+'_application_signed_verified',commercial:false,publication:false,scope:scope.customers,source_commit:commit,app_release:releaseId,application_sequence:sequence,catalog_sha256:sha(cat),ci_sha256:sha(ci),envelope_sha256:sha(env),acceptance_sha256:obsRaw?sha(obsRaw):null,expires_at:expires};
  await writeFile(join(temp,mode.toUpperCase()+'-PUBLIC.json'),JSON.stringify(receipt,null,2),{flag:'wx'});if(obsRaw)await writeFile(join(temp,'BETA-ACCEPTANCE-OBSERVATION.json'),obsRaw,{flag:'wx'});await absent(out);await rename(temp,out);return receipt;
 }finally{await rm(temp,{recursive:true,force:true});}
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 let raw;try{
 const [mode,php,ini,stableKeys,stablePub,betaKeys,betaPub,artifact,build,betaSigned,observation,out,confirm,...rest]=process.argv.slice(2);
 if(rest.length||confirm!=='--confirm-private-app-release'||!['beta','stable'].includes(mode))fail('Explicit private application signing required.');
 raw=readFileSync(0);const lines=[];let start=0;for(let i=0;i<raw.length;i++)if(raw[i]===10){let end=i;if(end>start&&raw[end-1]===13)end--;lines.push(raw.subarray(start,end));start=i+1;}
 const roles=mode==='beta'?['reviewer','owner','package','catalog']:['owner','package','catalog'];
 if(lines.length!==roles.length||start!==raw.length||lines.some(b=>b.length<16||b.length>128||b.some(c=>c<32||c===127)))fail('Independent masked passphrases required.');
 console.log(JSON.stringify(await signApplication({mode,php,ini,stableKeys,stablePub,betaKeys,betaPub,artifact,build,betaSigned,observation,out,passes:Object.fromEntries(roles.map((r,i)=>[r,lines[i]])),confirm:true}),null,2));
 }catch(e){console.error('Private application signing not confirmed: '+e.message);process.exitCode=1;}finally{if(raw)raw.fill(0);}
}
