// Verify both locally retained previous publication receipts and independent
// signed archive review using the protected prior engine, not the new policy.
import {createHash} from 'node:crypto';
import {readFile,lstat,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {execFileSync} from 'node:child_process';
const hex=/^[a-f0-9]{64}$/,check=(b,m)=>{if(!b)throw Error(m)};
const sha=b=>createHash('sha256').update(b).digest('hex');
const keys={review:'86c6b4a1e0aca3adeedcffad6f54e576aae63b97adbfd5e3d52b9356ce97f815',owner:'282d9ef0fcaa0ce55496774f9cb672225a5b6dbefc267ed8d358cdff980a5657',beta:'a0da20230aa62ad02f08c9ac1dedc50b7f49c27f7a4047475e7d5e11e15060e4',stable:'c1d510796613f9c0ae7a60cc538605d4f802ff2cad690f3be3d23b42448bc677'};
async function read(p,max=1073741824){const s=await lstat(p);check(s.isFile()&&!s.isSymbolicLink()&&s.size>0&&s.size<=max,'Unsafe prior file');const b=await readFile(p);check(b.length===s.size,'Prior file changed');return b}
async function json(p,max=262144){return JSON.parse(await read(p,max))}
async function hash(p){return sha(await read(p))}
function safeRelative(p){return typeof p==='string'&&!p.includes('\\')&&!p.startsWith('/')&&p.split('/').every(q=>q&&q!=='.'&&q!=='..')&&/^[a-zA-Z0-9_./-]+$/.test(p);}
export async function verifyPriorApp({previousWork,profileDir,betaRoleDir,stableRoleDir,php,ini,now=Math.floor(Date.now()/1000)},identities=keys){
 const kit=await json(join(previousWork,'KIT-SHA256.json')),plan=await json(join(previousWork,'PLAN.json')),pins=await json(join(previousWork,'CI-PINS.json'));
 check(Object.keys(kit).length>15&&Object.keys(kit).length<160,'Missing prior publisher inventory');
 for(const [p,h] of Object.entries(kit)){check(safeRelative(p)&&hex.test(h)&&await hash(join(previousWork,p))===h,'Prior protected kit differs: '+p)}
 const tag=plan.version.replaceAll('.','')+'-'+plan.source.slice(0,7);
 check(/^[a-f0-9]{40}$/.test(plan.source)&&Number.isSafeInteger(plan.sequence)&&plan.sequence>0&&Number.isSafeInteger(plan.schema_to)&&pins.source===plan.source,'Prior plan identity differs');
 const verifier=join(previousWork,'tools','deployment','pos-verify-publication.php');
 check(hex.test(kit['tools/deployment/pos-verify-publication.php']??''),'Prior independent verifier unpinned');
 const reviewer=join(profileDir,'epro-POS-Stable-Public','reviewer.pem'),owner=join(profileDir,'epro-POS-Stable-Public','owner.pem');
 check(await hash(reviewer)===identities.review&&await hash(owner)===identities.owner,'Prior review key pin differs');
 const base=join(previousWork,'exact-candidate');
 for(const [name,expected] of [['manifest.json',pins.manifestSha256],['release.zip',pins.archiveSha256],['build-evidence.json',pins.buildEvidenceSha256],['sbom.cdx.json',pins.sbomSha256]])check(await hash(join(base,name))===expected,'Prior reviewed build member differs');
 for(const [ch,roleDir,seat] of [['beta',betaRoleDir,'stg-pilot-fbb0a9a3055a464a'],['stable',stableRoleDir,'cashier-7050-01']]){
  const signed=join(profileDir,'epro-POS-'+ch+'-App'+tag),p0=join(signed,'bundle','p0'),cat=join(signed,'bundle','catalog.json');
  const r=await json(join(signed,ch.toUpperCase()+'-PUBLIC.json')),remote=await json(join(roleDir,'operator-app-'+tag+'-'+ch,'PUBLISHED-PUBLIC.json'));
  check(r.state==='private_'+ch+'_application_signed_verified'&&r.commercial===false&&r.source_commit===plan.source&&r.application_sequence===plan.sequence&&r.scope?.length===1&&r.scope[0]===seat&&remote.state==='published'&&remote.current_head===true&&remote.commercial===false&&remote.catalog_sha===r.catalog_sha256&&remote.version===plan.catalog&&await hash(cat)===r.catalog_sha256&&await hash(join(p0,'package.json'))===r.envelope_sha256,'Prior publication receipt differs');
  const root=join(profileDir,ch==='beta'?'POS-Beta-Public-R2':'epro-POS-Stable-Public','root.json');
  check(await hash(root)===identities[ch]&&await hash(join(p0,'ci.json'))===r.ci_sha256&&await hash(join(p0,'artifact.zip'))===pins.artifact.sha256,'Prior signed CI or root differs');
  const d=JSON.parse(Buffer.from((await json(join(p0,'decision.json'))).payload,'base64').toString('utf8')),at=d.issued_at;
  check(Number.isSafeInteger(at)&&at>0&&at<=now+60,'Invalid signed prior decision time');
  // Historical time is only for verifying the already-published prior receipt,
  // never used to approve or install a new package.
  const args=[...(ini?['-c',ini]:[]),verifier,join(p0,'ci.json'),join(p0,'decision.json'),ch==='stable'?join(p0,'beta-proof.json'):'-',reviewer,identities.review,owner,identities.owner,join(p0,'artifact.zip'),base,root,identities[ch],cat,join(p0,'package.json'),String(at)];
  let v;try{v=JSON.parse(execFileSync(php,args,{encoding:'utf8',timeout:180000,stdio:['ignore','pipe','pipe']}))}catch{throw Error('Prior independently signed package review refused')}
  check(v.catalog_sha256===r.catalog_sha256&&v.envelope_sha256===r.envelope_sha256&&v.package.source_commit===plan.source&&v.package.release_id===r.app_release&&v.package.sequence===plan.sequence&&v.package.file_manifest_sha256===pins.manifestSha256&&v.package.archive_sha256===pins.archiveSha256&&v.package.compatibility.schema_to===plan.schema_to&&v.rollout.mode==='pilot'&&v.rollout.customers.length===1&&v.rollout.customers[0]===seat,'Prior independently verified package differs');
 }
 return {commit:plan.source,sequence:plan.sequence,schema:plan.schema_to,archive_sha256:pins.archiveSha256,manifest_sha256:pins.manifestSha256,artifact_sha256:pins.artifact.sha256};
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 try{const [previousWork,profileDir,betaRoleDir,stableRoleDir,php,ini,out,...rest]=process.argv.slice(2);check(!rest.length&&out,'Prior validation arguments missing');const p=await verifyPriorApp({previousWork,profileDir,betaRoleDir,stableRoleDir,php,ini});await writeFile(out,JSON.stringify(p),{flag:'wx',mode:0o600});console.log(JSON.stringify({state:'prior_both_signed_private_publications_verified',commit:p.commit,sequence:p.sequence}));}catch(e){console.error('Prior private base not verified: '+e.message);process.exitCode=1}
}
