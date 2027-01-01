import test from 'node:test';
import assert from 'node:assert/strict';
import {validatePrivateProof,verifyScopedJobs} from '../../update-gateway/publisher-private-ci.mjs';
const head='a'.repeat(40),base='b'.repeat(40),harness='c'.repeat(40),hash='d'.repeat(64),branch='pos/fast-rehearsal-349';
const scope={head,base,runtime:{apache:'2.4.72',php:'8.4.29',mariadb:'11.8.9',vc:'14.52.37025.0'},required_jobs:['scope-plan','candidate-build','application-regression','native-fast-update','review-exact-candidate'],browser_tests:['tools/acceptance/pos-item-units.py']};
const old={sequence:6,schema:20261231020000,archive_sha256:hash,manifest_sha256:'e'.repeat(64)};
const next={...old,sequence:7,archive_sha256:'f'.repeat(64),manifest_sha256:'1'.repeat(64)};
const proof={format:1,state:'private_fast_application_lab_passed_not_release_authority',release_authorized:false,base_commit:base,head_commit:head,prior_archive_sha256:old.archive_sha256,prior_manifest_sha256:old.manifest_sha256,candidate_archive_sha256:next.archive_sha256,candidate_manifest_sha256:next.manifest_sha256,schema:old.schema,runtime:scope.runtime,open_shift_refused:true,backup_verified:true,no_migration:true,protected_tables_verified:true,runtime_unchanged:true,post_update_sale_and_stock_verified:true};
test('native proof binds exact base/candidate and all actual protected outcomes',()=>{
 assert.equal(validatePrivateProof(proof,scope,old,next).backup_verified,true);
 for(const k of ['open_shift_refused','backup_verified','no_migration','protected_tables_verified','runtime_unchanged','post_update_sale_and_stock_verified'])assert.throws(()=>validatePrivateProof({...proof,[k]:false},scope,old,next),/protection missing/);
 assert.throws(()=>validatePrivateProof({...proof,head_commit:base},scope,old,next),/source differs/);
 assert.throws(()=>validatePrivateProof({...proof,candidate_archive_sha256:hash},scope,old,next),/package differs/);
 assert.throws(()=>validatePrivateProof({...proof,runtime:{...scope.runtime,vc:'14.52.37024.0'}},scope,old,next),/VC runtime/);
 assert.throws(()=>validatePrivateProof(proof,scope,old,{...next,schema:old.schema+1}),/schema/);
});
test('reviewed schema pair requires positive migration, rollback and old DB proof',()=>{
 const schemaScope={...scope,profile:'private-app-schema',schema_migrations:[{path:'app/Database/Migrations/20270101153000_ItemUnitRelativePrices.php',sha256:hash},{path:'app/Database/Migrations/20270101160700_ItemUnitAnchorTables.php',sha256:hash}]};
 const candidate={...next,schema:20270101160700};
 const {schema,no_migration,...other}=proof;
 const schemaProof={...other,state:'private_schema_application_lab_passed_not_release_authority',schema_from:old.schema,schema_to:candidate.schema,schema_migrations:schemaScope.schema_migrations,migration_executed:true,old_database_unchanged:true,precommit_rollback_verified:true};
 assert.equal(validatePrivateProof(schemaProof,schemaScope,old,candidate).schema_to,candidate.schema);
 for(const k of ['migration_executed','old_database_unchanged','precommit_rollback_verified','backup_verified','protected_tables_verified']) assert.throws(()=>validatePrivateProof({...schemaProof,[k]:false},schemaScope,old,candidate),/protection missing/);
 assert.throws(()=>validatePrivateProof({...schemaProof,schema_to:old.schema},schemaScope,old,candidate),/schema/);
 assert.throws(()=>validatePrivateProof({...schemaProof,no_migration:true},schemaScope,old,candidate),/schema/);
 assert.throws(()=>validatePrivateProof(proof,schemaScope,old,candidate),/proof/);
});
const time=1798800000;
function provider({run={},jobs=undefined,artifacts=undefined}={}){
 const names=[...scope.required_jobs,...scope.browser_tests.map(p=>'browser-regression ('+p+')')];
 const expected=names.map((name,i)=>({id:i+50,name,run_id:25,status:'completed',conclusion:'success'}));
 const arts=['pos-private-rehearsal-scope','pos-private-rehearsal-fast-proof','pos-private-rehearsal-pair'].map((name,i)=>({id:i+90,name,size_in_bytes:20,expired:false,expires_at:new Date((time+600)*1000).toISOString(),digest:'sha256:'+hash,workflow_run:{id:25,head_sha:harness}}));
 return {runs:async()=>[{path:'.github/workflows/pos-private-app-rehearsal.yml',head_sha:harness,head_branch:branch,head_repository:{full_name:'e-proo/pos'},event:'push',id:25,run_attempt:1,status:'completed',conclusion:'success',...run}],jobs:async()=>jobs?jobs(expected):expected,artifacts:async()=>artifacts?artifacts(arts):arts};
}
const check=(p)=>verifyScopedJobs(p,scope,{harnessCommit:harness,harnessBranch:branch},time);
test('requires every exact focused job, no fake old matrix or omitted skips',async()=>{
 const p=await check(provider());
 assert.equal(p.jobs.length,6);
 await assert.rejects(check(provider({jobs:j=>j.slice(1)})),/inventory/);
 await assert.rejects(check(provider({jobs:j=>[...j,{...j[0]}]})),/inventory/);
 await assert.rejects(check(provider({jobs:j=>j.map((x,i)=>i===0?{...x,conclusion:'skipped'}:x)})),/not passing/);
 await assert.rejects(check(provider({run:{head_sha:head}})),/not accepted/);
 await assert.rejects(check(provider({artifacts:a=>a.map((x,i)=>i===1?{...x,expired:true}:x)})),/identity differs/);
});
