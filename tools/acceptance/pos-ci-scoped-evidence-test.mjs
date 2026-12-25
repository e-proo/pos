import test from 'node:test';
import assert from 'node:assert/strict';
import {scope,collectScopedEvidence} from './pos-ci-scoped-evidence.mjs';
const sha='1'.repeat(40),run={path:'.github/workflows/pos-native-schema-focused.yml',head_sha:sha,head_branch:'pos/development',head_repository:{full_name:'e-proo/pos'},event:'push',id:5,run_attempt:1,status:'completed',conclusion:'success'},job={name:'focused-schema',id:6,run_id:5,status:'completed',conclusion:'success'};
const provider=(runs=[run],jobs=[job])=>({runs:async()=>runs,jobs:async()=>jobs});
test('only known focused paths, exact latest trusted push jobs; no release authority',async()=>{
 assert.deepEqual(scope(['tools/acceptance/pos56-financial-rehearsal.py']),{profiles:['schema'],full_required:false});
 assert.deepEqual(scope(['tools/acceptance/pos-provider-staging-kit.mjs','tools/acceptance/pos-ci-impact.py']),{profiles:['impact','kit'],full_required:false});
 assert.deepEqual(scope(['tools/acceptance/pos-ci-dev-check.mjs','tools/acceptance/pos-ci-dev-check-test.mjs']),{profiles:['impact'],full_required:false});
 assert.deepEqual(scope(['tools/acceptance/pos-ci-scoped-evidence.mjs','.github/workflows/pos-ci-scoped-evidence.yml','docs/POS-57-SCOPED-EVIDENCE.md']),{profiles:['impact'],full_required:false});
 assert.equal(scope(['tools/acceptance/pos56-financial-rehearsal.py','app/Controllers/Sales.php']).full_required,true);
 assert.equal(scope(['tools/acceptance/pos56-financial-rehearsal.py','../unknown']).full_required,true);
 const a=await collectScopedEvidence(provider(),sha,['schema']);assert.equal(a.state,'focused_push_evidence_verified');assert.equal(a.release_authorized,false);assert.equal(a.reuse_authorized,false);
 for(const runs of [[{...run,event:'workflow_dispatch'}],[{...run,head_sha:'2'.repeat(40)}],[{...run,head_branch:'main'}],[]])assert.equal((await collectScopedEvidence(provider(runs),sha,['schema'])).state,'pending');
 for(const jobs of [[],[job,job],[{...job,conclusion:'skipped'}],[{...job,conclusion:'cancelled'}],[{...job,run_id:999}],[{...job,status:'in_progress'}],[{...job,name:'unknown'}]])await assert.rejects(collectScopedEvidence(provider([run],jobs),sha,['schema']));
 await assert.rejects(collectScopedEvidence(provider([run,{...run,id:7,conclusion:'failure'}]),sha,['schema']));
 const shadow={...run,path:'.github/workflows/pos-ci-impact-shadow.yml'};
 const sj=[{...job,name:'shadow'},{...job,id:7,name:'decision-gate-rehearsal'},{...job,id:8,name:'deliberately-skipped',conclusion:'skipped'}];
 assert.equal((await collectScopedEvidence(provider([shadow],sj),sha,['impact'])).state,'focused_push_evidence_verified');
 await assert.rejects(collectScopedEvidence(provider([shadow],sj.map(j=>j.name==='shadow'?{...j,conclusion:'skipped'}:j)),sha,['impact']));
});

test('style-only requires both the actual static job and exact distribution build without publication',async()=>{
 assert.deepEqual(scope(['public/css/pos-mobile-customers.css']),{profiles:['style-build','styles'],full_required:false});
 assert.deepEqual(scope(['tools/acceptance/pos-ci-style-assets.mjs']),{profiles:['style-build','styles'],full_required:false});
 assert.equal(scope(['public/css/pos-mobile-customers.css','app/Controllers/Sales.php']).full_required,true);
 assert.equal(scope(['public/css/pos-mobile-customers.css','tools/acceptance/pos-release-candidate.json']).full_required,true);
 const style={...run,path:'.github/workflows/pos-ci-style-assets.yml',id:10};
 const build={...run,path:'.github/workflows/build-release.yml',id:20};
 const step=name=>({name,status:'completed',conclusion:'success'});
 const bj=[
  {...job,id:21,run_id:20,name:'Build',steps:[step('Build frontend assets'),step('Create distribution archives')]},
  {...job,id:22,run_id:20,name:'Validate Docker Image (no registry publication)',steps:[step('Build Docker image without pushing')]},
  {...job,id:23,run_id:20,name:'Prepare Legacy Preview Draft',conclusion:'skipped'},
  {...job,id:24,run_id:20,name:'Create Official Release (Draft)',conclusion:'skipped'}
 ];
 const sj=[{...job,id:11,run_id:10,name:'style-assets'}];
 const p=(buildJobs=bj,styleJobs=sj)=>({runs:async()=>[style,build],jobs:async(id)=>id===20?buildJobs:styleJobs});
 assert.equal((await collectScopedEvidence(p(),sha,['style-build','styles'])).state,'focused_push_evidence_verified');
 await assert.rejects(collectScopedEvidence(p(bj.map(j=>j.id===21?{...j,steps:[{...j.steps[0],conclusion:'skipped'},j.steps[1]]}:j)),sha,['style-build','styles']));
 await assert.rejects(collectScopedEvidence(p(bj.map(j=>j.id===23?{...j,conclusion:'success'}:j)),sha,['style-build','styles']));
 await assert.rejects(collectScopedEvidence(p(bj,[]),sha,['style-build','styles']));
});

test('print-only fixture proof is not full UI, financial, database or release approval',async()=>{
 assert.deepEqual(scope(['tools/acceptance/pos-print-core-render.py']),{profiles:['print'],full_required:false});
 assert.deepEqual(scope(['tools/acceptance/pos-customer-export-visibility.php','.github/workflows/pos-ci-print-projection.yml']),{profiles:['print'],full_required:false});
 assert.equal(scope(['app/Libraries/PrintDocument.php','tools/acceptance/pos-print-core-render.py']).full_required,true);
 assert.equal(scope(['package-lock.json','tools/acceptance/pos-print-core-render.py']).full_required,true);
 const print={...run,path:'.github/workflows/pos-ci-print-projection.yml'};
 assert.equal((await collectScopedEvidence(provider([print],[{...job,name:'print-projection'}]),sha,['print'])).full_acceptance,false);
 await assert.rejects(collectScopedEvidence(provider([print],[{...job,name:'print-projection',conclusion:'skipped'}]),sha,['print']));
});
