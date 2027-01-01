<?php
declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosPrivateAppReview.php';
if($argc!==2)throw new RuntimeException('Exact scope JSON required.');
$s=json_decode(file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR);
$base=$s['base'];$head=$s['head'];$now=time();$harness=str_repeat('a',40);$branch='pos/fast-rehearsal-349';$hash=str_repeat('c',64);$seq=6;$schema=20261231020000;$schemaMode=$s['profile']==='private-app-schema';$target=$schemaMode?20270101160700:$schema;$count=0;
function ok(callable $f,string $label):void{global $count;$f();$count++;echo "PASS $label\n";}
function deny(callable $f,string $label):void{global $count;try{$f();}catch(RuntimeException $e){$count++;echo "PASS reject $label\n";return;}throw new RuntimeException("Accepted $label");}
$old=['commit'=>$base,'sequence'=>$seq,'schema'=>$schema,'archive_sha256'=>str_repeat('1',64),'manifest_sha256'=>str_repeat('2',64),'artifact_sha256'=>str_repeat('3',64)];
$new=['commit'=>$head,'sequence'=>$seq+1,'schema'=>$target,'archive_sha256'=>str_repeat('4',64),'manifest_sha256'=>str_repeat('5',64),'artifact_sha256'=>str_repeat('6',64)];
$makeArtifact=fn($a,$id)=>['commit'=>$a['commit'],'id'=>$id,'run_id'=>$id+10,'sha256'=>$a['artifact_sha256'],'bytes'=>100];
$nativeArtifact=fn($name,$id)=>['name'=>$name,'id'=>$id,'run_id'=>91,'sha256'=>$hash,'bytes'=>100,'expires_at'=>$now+1000];
$jobs=array_merge($s['required_jobs'],array_map(fn($p)=>'browser-regression ('.$p.')',$s['browser_tests']));
$entries=[];foreach($jobs as $i=>$name)$entries[]=['name'=>$name,'id'=>$i+1,'conclusion'=>'success'];
$proof=['base_commit'=>$base,'head_commit'=>$head,'prior_archive_sha256'=>$old['archive_sha256'],'prior_manifest_sha256'=>$old['manifest_sha256'],'candidate_archive_sha256'=>$new['archive_sha256'],'candidate_manifest_sha256'=>$new['manifest_sha256'],'schema'=>$schema,'runtime'=>$s['runtime'],'open_shift_refused'=>true,'backup_verified'=>true,'no_migration'=>true,'protected_tables_verified'=>true,'runtime_unchanged'=>true,'post_update_sale_and_stock_verified'=>true];
if($schemaMode){unset($proof['schema'],$proof['no_migration']);$proof+=['schema_from'=>$schema,'schema_to'=>$target,'schema_migrations'=>$s['schema_migrations'],'migration_executed'=>true,'old_database_unchanged'=>true,'precommit_rollback_verified'=>true];}
$e=['format'=>1,'kind'=>'pos-private-app-rehearsal-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$head,'verified_at'=>$now,'release_authorized'=>false,'scope'=>$s,'scope_sha256'=>hash('sha256',PosUpdateTrust::canonical($s)),'base'=>$old+['artifact'=>$makeArtifact($old,1)],'candidate'=>$new+['artifact'=>$makeArtifact($new,2)],'native'=>['path'=>'.github/workflows/pos-private-app-rehearsal.yml','harness_commit'=>$harness,'harness_branch'=>$branch,'run_id'=>91,'attempt'=>1,'jobs'=>$entries,'scope_artifact'=>$nativeArtifact('pos-private-rehearsal-scope',11),'proof_artifact'=>$nativeArtifact('pos-private-rehearsal-fast-proof',12),'pair_artifact'=>$nativeArtifact('pos-private-rehearsal-pair',13)],'proof'=>$proof];
$check=fn(array $v)=>PosPrivateAppReview::evidence($v,$old,$new,$harness,$branch,$now);
ok(fn()=>$check($e),'JS exact-scope and PHP independent reconstruction agree');
$bad=$e;$bad['scope']['paths'][]='app/Config/Routes.php';deny(fn()=>$check($bad),'protected app configuration');
$bad=$e;$bad['scope']['browser_tests']=[];deny(fn()=>$check($bad),'omitted browser tests');
$bad=$e;array_pop($bad['native']['jobs']);deny(fn()=>$check($bad),'missing job');
$bad=$e;$bad['native']['jobs'][0]['conclusion']='skipped';deny(fn()=>$check($bad),'skipped job');
$bad=$e;$bad['native']['proof_artifact']['expires_at']=$now;deny(fn()=>$check($bad),'expired proof');
$bad=$e;$bad['native']['harness_commit']=$head;deny(fn()=>$check($bad),'unreviewed harness');
$bad=$e;$bad['base']['manifest_sha256']=$hash;deny(fn()=>$check($bad),'wrong installed baseline');
$bad=$e;$bad['candidate']['archive_sha256']=$hash;deny(fn()=>$check($bad),'wrong candidate bytes');
$bad=$e;$bad['proof']['backup_verified']=false;deny(fn()=>$check($bad),'unverified backup');
$bad=$e;$bad['proof']['runtime']['php']='8.4.28';deny(fn()=>$check($bad),'wrong runtime');
if($schemaMode){
 foreach(['migration_executed','precommit_rollback_verified','old_database_unchanged'] as $field){$bad=$e;$bad['proof'][$field]=false;deny(fn()=>$check($bad),$field);}
 $bad=$e;$bad['proof']['schema_to']++;deny(fn()=>$check($bad),'schema target differs');
 $bad=$e;array_pop($bad['scope']['schema_migrations']);deny(fn()=>$check($bad),'incomplete reviewed migration chain');
}else{$bad=$e;$bad['proof']['no_migration']=false;deny(fn()=>$check($bad),'migration');}
$decision=['domain'=>'beta','visibility'=>'private','rollout'=>['mode'=>'pilot','customers'=>['stg-pilot-fbb0a9a3055a464a']],'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'3.3.2','manager_max'=>'3.3.2','migration'=>$schemaMode?'schema':'none','schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$target,'from_sequence_min'=>$seq,'from_sequence_max'=>$seq,'runtime_min'=>$s['runtime'],'runtime_max'=>$s['runtime']]];
ok(fn()=>PosPrivateAppReview::privateDecision($decision,$seq,$schema,$target),'one exact private Beta seat');
$d=$decision;$d['visibility']='public';deny(fn()=>PosPrivateAppReview::privateDecision($d,$seq,$schema,$target),'public visibility');
$d=$decision;$d['rollout']=['mode'=>'all','customers'=>[]];deny(fn()=>PosPrivateAppReview::privateDecision($d,$seq,$schema,$target),'all scope');
$d=$decision;$d['domain']='stable';deny(fn()=>PosPrivateAppReview::privateDecision($d,$seq,$schema,$target),'cross-channel seat');
$d=$decision;$d['compatibility']['schema_to']++;deny(fn()=>PosPrivateAppReview::privateDecision($d,$seq,$schema,$target),'schema change');
echo "Total $count passed (synthetic evidence, not release authorization).\n";
