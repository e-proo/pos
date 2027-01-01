// Disposable test of the owner-local prior signed proof verification.
// No real credentials, no service access, no production mutation.
import {mkdtemp,readFile,writeFile,copyFile,cp,mkdir,readdir,rm} from 'node:fs/promises';
import {join,dirname,relative} from 'node:path';
import {tmpdir} from 'node:os';
import {fileURLToPath} from 'node:url';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
import {verifyPriorApp} from '../publisher-v2/Verify-PriorApp.mjs';
const root=fileURLToPath(new URL('../../',import.meta.url));
const fixture=process.env.POS85_SCOPED_FIXTURE;
if(!fixture||!fixture.startsWith('/tmp/pos85-review-fixture-'))throw Error('Disposable public fixture required');
const temp=await mkdtemp(join(tmpdir(),'pos85-prior-test-')),read=n=>readFile(join(fixture,n)),sha=b=>createHash('sha256').update(b).digest('hex');
try{
 const previousWork=join(temp,'prior'),profileDir=join(temp,'profile'),betaRoleDir=join(temp,'betaRole'),stableRoleDir=join(temp,'stableRole');
 for(const d of [previousWork,profileDir,betaRoleDir,stableRoleDir])await mkdir(d);
 const reviewDir=join(previousWork,'tools','deployment');await mkdir(dirname(reviewDir),{recursive:true});await cp(join(root,'tools','deployment'),reviewDir,{recursive:true});
 await copyFile(join(fixture,'pos-private-app-reviewed-context.json'),join(reviewDir,'pos-private-app-reviewed-context.json'));
 const base=join(previousWork,'exact-candidate');await mkdir(base);
 for(const n of ['release.zip','manifest.json','build-evidence.json','sbom.cdx.json'])await copyFile(join(fixture,n),join(base,n));
 const m=JSON.parse(await read('manifest.json')),tag=m.version.replaceAll('.','')+'-'+m.commit.slice(0,7);
 const proof=JSON.parse(await read('pins.json'));
 const plan={source:m.commit,version:m.version,sequence:m.sequence,schema_to:20261231020000,catalog:1};
 const pins={source:m.commit,manifestSha256:sha(await read('manifest.json')),archiveSha256:sha(await read('release.zip')),buildEvidenceSha256:sha(await read('build-evidence.json')),sbomSha256:sha(await read('sbom.cdx.json')),artifact:{sha256:sha(await read('artifact.zip'))}};
 await writeFile(join(previousWork,'PLAN.json'),JSON.stringify(plan));await writeFile(join(previousWork,'CI-PINS.json'),JSON.stringify(pins));
 const kit={};async function inventory(dir){for(const n of await readdir(dir,{withFileTypes:true})){const p=join(dir,n.name);if(n.isDirectory())await inventory(p);else kit[relative(previousWork,p).replaceAll('\\','/')]=sha(await readFile(p));}}
 await inventory(reviewDir);kit['PLAN.json']=sha(await readFile(join(previousWork,'PLAN.json')));kit['CI-PINS.json']=sha(await readFile(join(previousWork,'CI-PINS.json')));
 await writeFile(join(previousWork,'KIT-SHA256.json'),JSON.stringify(kit));
 const pub={beta:join(profileDir,'POS-Beta-Public-R2'),stable:join(profileDir,'epro-POS-Stable-Public')};
 for(const d of Object.values(pub))await mkdir(d);
 for(const key of ['reviewer','owner'])await copyFile(join(fixture,key==='reviewer'?'review.pem':'owner.pem'),join(pub.stable,key+'.pem'));
 const identities={review:sha(await read('review.pem')),owner:sha(await read('owner.pem')),beta:sha(await read('beta-root.json')),stable:sha(await read('stable-root.json'))};
 for(const [ch,role,seat] of [['beta',betaRoleDir,'stg-pilot-fbb0a9a3055a464a'],['stable',stableRoleDir,'cashier-7050-01']]){
  await copyFile(join(fixture,ch+'-root.json'),join(pub[ch],'root.json'));
  const signed=join(profileDir,'epro-POS-'+ch+'-App'+tag),bundle=join(signed,'bundle'),p0=join(bundle,'p0');await mkdir(p0,{recursive:true});
  for(const [n,dst] of [['ci.json','ci.json'],['artifact.zip','artifact.zip'],[ch+'-decision.json','decision.json'],[ch+'-package.json','package.json']])await copyFile(join(fixture,n),join(p0,dst));
  if(ch==='stable')await copyFile(join(fixture,'beta-proof.json'),join(p0,'beta-proof.json'));
  await copyFile(join(fixture,ch+'-catalog.json'),join(bundle,'catalog.json'));
  const receipt={state:'private_'+ch+'_application_signed_verified',commercial:false,scope:[seat],source_commit:m.commit,app_release:m.id,application_sequence:m.sequence,catalog_sha256:sha(await read(ch+'-catalog.json')),envelope_sha256:sha(await read(ch+'-package.json')),ci_sha256:sha(await read('ci.json'))};
  await writeFile(join(signed,ch.toUpperCase()+'-PUBLIC.json'),JSON.stringify(receipt));
  const op=join(role,'operator-app-'+tag+'-'+ch);await mkdir(op);await writeFile(join(op,'PUBLISHED-PUBLIC.json'),JSON.stringify({state:'published',current_head:true,commercial:false,catalog_sha:receipt.catalog_sha256,version:1}));
 }
 const args={previousWork,profileDir,betaRoleDir,stableRoleDir,php:process.env.POS_TEST_PHP??'php',now:proof.now};
 const verified=await verifyPriorApp(args,identities);assert.equal(verified.commit,m.commit);assert.equal(verified.artifact_sha256,pins.artifact.sha256);
 await writeFile(join(base,'manifest.json'),'tampered');
 await assert.rejects(verifyPriorApp(args,identities),/Prior reviewed build member differs/);
 console.log('PASS previous exact signed publications independently verified; changed prior manifest rejected.');
}finally{await rm(temp,{recursive:true,force:true})}
