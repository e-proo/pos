// Candidate admission rehearsal. This module is not enabled in v1's signer.
// It independently validates exact scope, artifacts and actual job identities;
// no key handling, upload, publication, or "skip means success" conversion.
import {canonical,hashCandidateFile} from './publisher-ci.mjs';
import {exactReleaseScope} from '../tools/acceptance/pos-private-app-scope.mjs';
import {selectExactArtifact} from '../tools/acceptance/pos-private-artifacts.mjs';
import {createHash} from 'node:crypto';

const REPO='e-proo/pos',BRANCH='pos/development',REHEARSAL='.github/workflows/pos-private-app-rehearsal.yml',LIVE='.github/workflows/pos-private-app-candidate.yml';
const hex=(v,n=64)=>typeof v==='string'&&v.length===n&&/^[a-f0-9]+$/.test(v);
const positive=v=>Number.isSafeInteger(v)&&v>0;
const requireThat=(v,m)=>{if(!v)throw Error(m)};
const digest=v=>createHash('sha256').update(canonical(v)).digest('hex');
const same=(a,b)=>canonical(a)===canonical(b);

export function validatePrivateProof(proof,scope,base,candidate){
  const schemaMode=scope.profile==='private-app-schema';
  const expectedState=schemaMode?'private_schema_application_lab_passed_not_release_authority':'private_fast_application_lab_passed_not_release_authority';
  requireThat(proof?.format===1&&proof.state===expectedState&&proof.release_authorized===false,'Missing native application proof');
  requireThat(proof.base_commit===scope.base&&proof.head_commit===scope.head,'Native proof source differs');
  for(const [name,artifact] of [['prior',base],['candidate',candidate]]){
    for(const key of ['archive_sha256','manifest_sha256']){
      requireThat(hex(artifact[key])&&proof[name+'_'+key]===artifact[key],'Native proof package differs');
    }
  }
  requireThat(positive(base.sequence)&&candidate.sequence===base.sequence+1&&positive(base.schema),'Native proof schema or sequence differs');
  if(schemaMode){
    const versions=scope.schema_migrations?.map(m=>Number(/^app\/Database\/Migrations\/(\d{14})_/.exec(m.path)?.[1]));
    requireThat(versions?.length>0&&versions.every(v=>Number.isSafeInteger(v)&&v>base.schema)&&candidate.schema===Math.max(...versions)&&proof.schema_from===base.schema&&proof.schema_to===candidate.schema&&same(proof.schema_migrations,scope.schema_migrations)&&!('no_migration' in proof),'Native proof schema or sequence differs');
  }else requireThat(candidate.schema===base.schema&&proof.schema===base.schema&&!('migration_executed' in proof),'Native proof schema or sequence differs');
  const rt=proof.runtime,expected=scope.runtime;
  requireThat(rt&&rt.apache===expected.apache&&rt.php===expected.php&&rt.mariadb===expected.mariadb&&typeof rt.vc==='string'&&/^\d+\.\d+\.\d+\.\d+$/.test(rt.vc),'Native proof runtime differs');
  const vc=rt.vc.split('.').map(Number),min=expected.vc.split('.').map(Number);
  const compared=vc.findIndex((a,i)=>a!==min[i]);
  requireThat(compared===-1||vc[compared]>min[compared],'Native VC runtime below accepted minimum');
  const keys=['open_shift_refused','backup_verified','protected_tables_verified','runtime_unchanged','post_update_sale_and_stock_verified',...(schemaMode?['migration_executed','old_database_unchanged','precommit_rollback_verified']:['no_migration'])];
  for(const key of keys)requireThat(proof[key]===true,'Native protection missing: '+key);
  return {base_commit:proof.base_commit,head_commit:proof.head_commit,prior_archive_sha256:proof.prior_archive_sha256,candidate_archive_sha256:proof.candidate_archive_sha256,prior_manifest_sha256:proof.prior_manifest_sha256,candidate_manifest_sha256:proof.candidate_manifest_sha256,...(schemaMode?{schema_from:proof.schema_from,schema_to:proof.schema_to,schema_migrations:proof.schema_migrations}:{schema:proof.schema}),runtime:rt,...Object.fromEntries(keys.map(k=>[k,true]))};
}
export async function verifyScopedJobs(provider,scope,{harnessCommit,harnessBranch},now=Math.floor(Date.now()/1000)){
  requireThat(hex(harnessCommit,40)&&typeof harnessBranch==='string'&&/^pos\/(?:development|fast-rehearsal-[0-9]+)$/.test(harnessBranch),'Unreviewed rehearsal identity');
  const live=harnessBranch===BRANCH;
  requireThat(!live||harnessCommit===scope.head,'Live scoped workflow must be the exact candidate commit');
  const path=live?LIVE:REHEARSAL;
  const runs=await provider.runs(harnessCommit);
  const latest=runs.filter(r=>r.path===path&&r.head_sha===harnessCommit&&r.head_branch===harnessBranch&&r.head_repository?.full_name===REPO&&['push','workflow_dispatch'].includes(r.event)).sort((a,b)=>b.id-a.id)[0];
  requireThat(latest&&positive(latest.id)&&positive(latest.run_attempt)&&latest.status==='completed'&&latest.conclusion==='success','Exact focused workflow is not accepted');
  const expected=[...(live?['scope-route / route']:[]),...scope.required_jobs,...scope.browser_tests.map(p=>'browser-regression ('+p+')')].sort();
  const jobs=await provider.jobs(latest.id);
  requireThat(same(jobs.map(j=>j.name).sort(),expected),'Focused job inventory differs');
  const ids=new Set();
  for(const j of jobs){
    requireThat(positive(j.id)&&!ids.has(j.id)&&j.run_id===latest.id&&j.status==='completed'&&j.conclusion==='success','Focused job missing or not passing: '+j.name);
    ids.add(j.id);
  }
  const arts=await provider.artifacts(latest.id);
  const evidenceArtifact=name=>{
    const found=arts.filter(a=>a.name===name);
    requireThat(found.length===1,'Focused artifact missing or ambiguous: '+name);
    const a=found[0],exp=Math.floor(Date.parse(a.expires_at)/1000);
    requireThat(positive(a.id)&&positive(a.size_in_bytes)&&a.size_in_bytes<=1073741824&&a.expired===false&&exp>now&&typeof a.digest==='string'&&a.digest.startsWith('sha256:')&&hex(a.digest.slice(7))&&a.workflow_run?.id===latest.id&&a.workflow_run?.head_sha===harnessCommit,'Focused artifact identity differs: '+name);
    return {id:a.id,run_id:latest.id,name:a.name,sha256:a.digest.slice(7),bytes:a.size_in_bytes,expires_at:exp};
  };
  return {path,run_id:latest.id,attempt:latest.run_attempt,harness_commit:harnessCommit,harness_branch:harnessBranch,jobs:jobs.map(j=>({id:j.id,name:j.name,conclusion:j.conclusion})).sort((a,b)=>a.name.localeCompare(b.name,'en')),scope_artifact:evidenceArtifact('pos-private-rehearsal-scope'),proof_artifact:evidenceArtifact('pos-private-rehearsal-fast-proof'),pair_artifact:evidenceArtifact('pos-private-rehearsal-pair')};
}
// Inputs must be read from verified prior signed receipts and exact candidate
// manifests by the separately reviewed publisher. This does not itself verify
// those signatures. The owner-local operator must do so before any admission.
// The readVerifiedJson callback must verify raw ZIP size + digest and strict
// single-file inventory before returning JSON. It is intentionally separate
// from role signing and is not invoked by the existing publisher.
export async function collectPrivateRehearsal(provider,{checkout,base,candidate,candidateFile,harnessCommit,harnessBranch,readVerifiedJson},now=Math.floor(Date.now()/1000)){
  requireThat(hex(base?.commit,40)&&hex(candidate?.commit,40)&&base.commit!==candidate.commit,'Missing exact accepted application base');
  const scope=exactReleaseScope(checkout,base.commit,candidate.commit);
  requireThat(scope.profile.startsWith('private-app-')&&scope.release_authorized===false,'Full acceptance required');
  const native=await verifyScopedJobs(provider,scope,{harnessCommit,harnessBranch},now);
  const actualScope=await readVerifiedJson(native.scope_artifact,'scope.json');
  requireThat(same(actualScope,scope),'Hosted source scope differs from independent checkout');
  const proof=validatePrivateProof(await readVerifiedJson(native.proof_artifact,'private-fast-proof.json'),scope,base,candidate);
  const baseArtifact=await selectExactArtifact(provider,base.commit),build=await selectExactArtifact(provider,candidate.commit);
  requireThat(base.artifact_sha256===baseArtifact.sha256,'Prior accepted build artifact differs');
  const file=await hashCandidateFile(candidateFile);
  requireThat(file.sha256===build.sha256&&file.bytes===build.bytes&&candidate.artifact_sha256===file.sha256,'Exact candidate archive differs');
  return {format:1,kind:'pos-private-app-rehearsal-evidence',repository:REPO,branch:BRANCH,commit:candidate.commit,verified_at:now,base:{...base,artifact:baseArtifact},candidate:{...candidate,artifact:build},scope,scope_sha256:digest(scope),native,proof,release_authorized:false};
}
