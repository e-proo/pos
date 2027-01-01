// Reproducible reviewed owner-local publisher v2 source-only kit.
// No keys, tokens, signed packages, current plan, or private data are included.
import {readFile,writeFile,mkdir,readdir,lstat,copyFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {execFileSync} from 'node:child_process';
import {resolve,join,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
const here=dirname(fileURLToPath(import.meta.url)),root=resolve(here,'../..');
const sha=b=>createHash('sha256').update(b).digest('hex');
const check=(b,m)=>{if(!b)throw Error(m)};
const engineRoot=['Collect-AppBetaAcceptance.ps1','Confirm-AppBeta.mjs','Get-ReleaseRoleFolder.ps1','Install-PosBeta.ps1','PosNative.psm1','Prepare-Candidate.mjs','Prepare-ScopedCandidate.mjs','Publish-AppRelease.ps1','Publish-POS.ps1','Release-App.ps1','ReleasePlan.mjs','Renew-ReleaseRoles.mjs','Sign-AppRelease.mjs','Test-PublisherState.ps1','Verify-FastContract.mjs','Verify-PriorApp.mjs','publisher-engine.test.mjs'];
const deployment=['PosApplicationPackage.php','PosManagerPublisherReview.php','PosManagerRelease.php','PosPublisherReview.php','PosPrivateAppReview.php','PosRelease.php','PosRuntimePackage.php','PosRuntimePublisherReview.php','PosUpdateTrust.php','PosUpdateTrustStore.php','pos-publisher-review.php','pos-verify-publication.php','pos-private-app-scope-policy.json','pos-private-proof-artifact.php','pos-private-package-artifact.php'].map(x=>'tools/deployment/'+x);
const acceptance=['pos-private-app-scope.mjs','pos-private-artifacts.mjs','pos-private-release-route.mjs'].map(x=>'tools/acceptance/'+x);
const gateway=['update-gateway/publisher-ci.mjs','update-gateway/publisher-private-ci.mjs'];
const workflows=['pos-private-release-route.yml','pos-private-app-candidate.yml','pos-development-focused.yml','phpunit.yml','main.yml','php-linter.yml','pos-windows-deployment.yml','pos-native-windows-integration.yml','pos-update-gateway.yml','build-release.yml'].map(x=>'.github/workflows/'+x);
const harness=['pos-private-app-scope-test.mjs','pos-private-artifacts-test.mjs','pos-private-release-route-test.mjs','pos-private-review-evidence-test.mjs','pos-private-review-policy-test.php','pos-private-schema-pair-test.php','pos-private-signed-review-test.php','pos-private-provider-test.mjs','pos-private-prior-review-test.mjs','pos-private-browser-lab.sh','pos-private-extract-artifact.py','pos-private-fast-apply.ps1','pos-private-fast-fixture.php','pos-private-fast-ui.py'].map(x=>'tools/acceptance/'+x);
export async function buildKit(target){
 const out=resolve(target);check(!out.startsWith(root+'/'),'Choose external fresh output directory');await mkdir(out,{recursive:false});
 const mapping=[...engineRoot.map(n=>['tools/publisher-v2/'+n,n]),...deployment.map(n=>[n,n]),...acceptance.map(n=>[n,n]),...gateway.map(n=>[n,n]),['update-gateway/publisher-ci.mjs','publisher-ci.mjs']];
 const manifest={};
 for(const [src,dst] of mapping){const p=join(root,src),st=await lstat(p);check(st.isFile()&&!st.isSymbolicLink(),'Unsafe publisher source');const d=join(out,dst);await mkdir(dirname(d),{recursive:true});await copyFile(p,d,1);manifest[dst]=sha(await readFile(d))}
 const policyFiles=[...new Set([...mapping.map(x=>x[0]),...workflows,...harness,'tools/deployment/pos-candidate-request.mjs','tools/publisher-v2/build-kit.mjs','tools/publisher-v2/README-AR.txt','tools/publisher-v2/publisher-ci.mjs','docs/POS-85-PRIVATE-FAST-RELEASE.md','docs/POS-95-SCOPED-TESTING.md'])].sort();
 const policyCommit=execFileSync('git',['-C',root,'rev-parse','HEAD'],{encoding:'utf8'}).trim();check(/^[a-f0-9]{40}$/.test(policyCommit),'Exact reviewed policy commit required');
 const policy={format:1,kind:'pos-private-app-reviewed-policy',policy_commit:policyCommit,files:Object.fromEntries(await Promise.all(policyFiles.map(async n=>[n,sha(await readFile(join(root,n)))])))};
 if(process.env.POS_PUBLISHER_REVIEW_FIXTURE!=='1'){
   for(const [n,h] of Object.entries(policy.files))check(sha(execFileSync('git',['-C',root,'show',policyCommit+':'+n],{maxBuffer:16*1024*1024}))===h,'Build the kit only from the exact reviewed policy commit: '+n);
 }
 const b=Buffer.from(JSON.stringify(policy));await writeFile(join(out,'POLICY-SHA256.json'),b,{flag:'wx'});manifest['POLICY-SHA256.json']=sha(b);
 await writeFile(join(out,'ENGINE-SHA256.json'),JSON.stringify(Object.fromEntries(Object.entries(manifest).sort(([a],[b])=>a.localeCompare(b,'en')))),{flag:'wx'});
 await copyFile(join(here,'README-AR.txt'),join(out,'README-AR.txt'),1);
 console.log(JSON.stringify({state:'unsigned_review_kit_sources_prepared',files:Object.keys(manifest).length,policy_sha256:sha(b),engine_sha256:sha(await readFile(join(out,'ENGINE-SHA256.json')))}));
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){try{check(process.argv.length===3,'Use fresh external output directory');await buildKit(process.argv[2])}catch(e){console.error(e.message);process.exitCode=1}}
