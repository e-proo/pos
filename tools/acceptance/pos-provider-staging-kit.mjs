// Explicit local-only synthetic staging fixture. NOT commercial CI/release evidence.
import {mkdir,mkdtemp,readFile,writeFile,copyFile,lstat,rm} from 'node:fs/promises';
import {join,resolve,dirname} from 'node:path';
import {tmpdir} from 'node:os';
import {constants} from 'node:fs';
import {createHash} from 'node:crypto';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {fileURLToPath,pathToFileURL} from 'node:url';
const exec=promisify(execFile);
const fixtureScript=fileURLToPath(new URL('./pos-publisher-authority-fixture.php',import.meta.url));
const sha=b=>createHash('sha256').update(b).digest('hex');
const payload=b=>JSON.parse(Buffer.from(JSON.parse(b.toString('utf8')).payload,'base64'));
const files={
  'catalog.json':'beta-catalog.json',
  'p0/ci.json':'ci.json','p0/decision.json':'beta-decision.json','p0/artifact.zip':'artifact.zip',
  'p0/package.json':'beta-package.json','p0/manifest.json':'manifest.json','p0/release.zip':'release.zip',
  'p0/build-evidence.json':'build-evidence.json','p0/sbom.cdx.json':'sbom.cdx.json'
};
export async function prepareSyntheticStagingKit(destination,confirm,{php=process.env.POS_TEST_PHP??'php',now=()=>Math.floor(Date.now()/1000)}={}){
  if(confirm!=='--confirm-synthetic-staging')throw Error('Explicit synthetic provider-staging fixture confirmation required.');
  const out=resolve(destination);
  const parent=await lstat(dirname(out));
  if(!parent.isDirectory()||parent.isSymbolicLink())throw Error('Output parent must be an existing ordinary local directory.');
  // Never overwrite, reuse or operate on an existing directory.
  await mkdir(out,{mode:0o700});
  const tmp=await mkdtemp(join(tmpdir(),'pos-staging-kit-fixture-'));let success=false;
  try{
    await exec(php,[fixtureScript,tmp,'staging'],{timeout:90000,maxBuffer:2*1024*1024});
    const read=n=>readFile(join(tmp,n)),pins=JSON.parse(await read('pins.json'));
    const catalog=payload(await read('beta-catalog.json')),pkg=payload(await read('beta-package.json'));
    const decision=payload(await read('beta-decision.json')),archive=await read('release.zip'),manifest=await read('manifest.json');
    if(catalog.domain!=='beta'||catalog.packages.length!==1||pkg.domain!=='beta'||pkg.visibility!=='private'||pkg.package_type!=='application'||
       catalog.packages[0].release_id!==pkg.release_id||catalog.packages[0].envelope_sha256!==sha(await read('beta-package.json'))||
       pkg.archive_sha256!==sha(archive)||pkg.archive_bytes!==archive.length||pkg.file_manifest_sha256!==sha(manifest)||
       decision.rollout.mode!=='pilot'||JSON.stringify(decision.rollout.customers)!=='["stg-customer-test-1"]'||
       pkg.expires_at<=now()||catalog.expires_at<=now()||pins.beta_root_pin!==sha(await read('beta-root.json'))||
       pins.stable_root_pin!==sha(await read('stable-root.json')))throw Error('Unexpected synthetic fixture identity; no kit emitted.');
    const keys=join(out,'public-keys'),bundle=join(out,'reviewed-bundle');await mkdir(keys);await mkdir(join(bundle,'p0'),{recursive:true});
    for(const n of ['review.pem','owner.pem','beta-root.json','stable-root.json']){
      const bytes=await read(n);if(bytes.includes(Buffer.from('PRIVATE KEY-----')))throw Error('Private key marker unexpectedly present.');
      await writeFile(join(keys,n),bytes,{flag:'wx'});
    }
    const identity={sha256:sha(archive),bytes:archive.length};
    await writeFile(join(out,'pins.json'),JSON.stringify({review_pin:pins.review_pin,owner_pin:pins.owner_pin,beta_root_pin:pins.beta_root_pin,stable_root_pin:pins.stable_root_pin},null,2)+'\n',{flag:'wx'});
    await writeFile(join(out,'archive-identity.json'),JSON.stringify(identity,null,2)+'\n',{flag:'wx'});
    for(const [target,source] of Object.entries(files))await copyFile(join(tmp,source),join(bundle,target),constants.COPYFILE_EXCL);
    const report={format:1,state:'synthetic_provider_staging_kit',commercial:false,field_acceptance:false,resource_created:false,
      fixture_customer:'stg-customer-test-1',release_id:pkg.release_id,archive_sha256:identity.sha256,archive_bytes:identity.bytes,
      expires_at:Math.min(pkg.expires_at,catalog.expires_at,payload(await read('beta-root.json')).expires_at),
      use:'Dedicated staging transport smoke ONLY; NOT commercial CI, real app or Windows installation. Never use these roots for production.'};
    await writeFile(join(out,'TEST-ONLY.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'});success=true;return report;
  }finally{
    await rm(tmp,{recursive:true,force:true});
    if(!success)await rm(out,{recursive:true,force:true});
  }
}
if(process.argv[1]&&import.meta.url===pathToFileURL(resolve(process.argv[1])).href){
  if(process.argv.length!==4){process.stderr.write('Usage: node tools/acceptance/pos-provider-staging-kit.mjs NEW_DIRECTORY --confirm-synthetic-staging\n');process.exitCode=2;}
  else try{console.log(JSON.stringify(await prepareSyntheticStagingKit(process.argv[2],process.argv[3]),null,2));}
  catch{process.stderr.write('Synthetic staging fixture preparation failed; no publication or resource mutation.\n');process.exitCode=1;}
}
