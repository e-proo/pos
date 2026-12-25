<?php
declare(strict_types=1);
require __DIR__.'/pos-manager-release.php';
require dirname(__DIR__).'/deployment/PosManagerPublisherReview.php';
$before=$n;$folder=$r.'/manager-review';mkdir($folder);
foreach(['release.zip','manifest.json'] as $f)copy($d2.'/'.$f,$folder.'/'.$f);
$m=PosManagerRelease::inspect($folder.'/release.zip',$folder.'/manifest.json');
$proof=['format'=>1,'commit'=>$m['commit'],'manifest_sha256'=>hash_file('sha256',$folder.'/manifest.json'),'archive_sha256'=>hash_file('sha256',$folder.'/release.zip'),'native_run_id'=>7001,'base_origin'=>'approved_release','base_commit'=>str_repeat('a',40),'base_ci_sha256'=>str_repeat('1',64),'base_owner_sha256'=>str_repeat('2',64),'base_root_sha256'=>str_repeat('3',64),'base_catalog_sha256'=>str_repeat('4',64),'base_envelope_sha256'=>str_repeat('5',64),'base_bootstrap_sha256'=>str_repeat('6',64),'base_bootstrap_archive_sha256'=>str_repeat('8',64),'target_bootstrap_sha256'=>str_repeat('6',64),'base_version'=>'1.0.0','base_sequence'=>1,'base_manifest_sha256'=>hash_file('sha256',$d1.'/manifest.json'),'base_archive_sha256'=>hash_file('sha256',$d1.'/release.zip'),'target_version'=>'2.0.0','target_sequence'=>2,'runtime_versions'=>$rt,'schema_version'=>$schema,'checks'=>array_fill_keys(['signed_update','corrupt_denied','interrupted_recovery','replay_denied','app_requires_target','app_preserved','runtime_preserved','db_grants_preserved','lan_preserved','service_pids_preserved','http_ready'],true)];
put($folder.'/manager-acceptance.json',can($proof));
$artifact=$r.'/manager-review.zip';
function archiveManagerProof(string $folder,string $artifact):void{
    $z=new ZipArchive();if($z->open($artifact,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('fixture manager proof archive');
    foreach(['manifest.json','release.zip','manager-acceptance.json'] as $f){$z->addFile($folder.'/'.$f,$f);$z->setExternalAttributesName($f,ZipArchive::OPSYS_UNIX,0100600<<16);}
    if(!$z->close())throw new RuntimeException('fixture manager proof close');
}
archiveManagerProof($folder,$artifact);
$reviewer=fkey();$owner=fkey();$other=fkey();
$ci=['format'=>1,'kind'=>'pos-manager-ci-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$m['commit'],'verified_at'=>$now,'native_run_id'=>7001,'native_job_id'=>7002,'native_conclusion'=>'success','foundation_run_id'=>7003,'foundation_conclusion'=>'success','artifact'=>['id'=>7004,'run_id'=>7001,'name'=>'pos-manager-review-candidate-'.$m['commit'].'-2','bytes'=>filesize($artifact),'sha256'=>hash_file('sha256',$artifact),'expires_at'=>$now+3600]];
$ciRaw=PosPublisherReview::sign($ci,$reviewer);
$d=['format'=>1,'kind'=>'pos-manager-owner-decision','ci_sha256'=>hash('sha256',$ciRaw),'source_commit'=>$m['commit'],'release_id'=>$m['id'],'archive_sha256'=>$proof['archive_sha256'],'manifest_sha256'=>$proof['manifest_sha256'],'acceptance_sha256'=>hash_file('sha256',$folder.'/manager-acceptance.json'),'domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Synthetic independent manager review','compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'1.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1],'rollout'=>['mode'=>'pilot','customers'=>['fixture-customer']],'beta_acceptance_sha256'=>null];
$decision=PosPublisherReview::sign($d,$owner);
function managerAuthorize(string $ci,string $d,?string $beta=null):array{global $reviewer,$owner,$artifact,$folder,$now;return PosManagerPublisherReview::authorize($ci,$d,$beta,fPem($reviewer),kid($reviewer),fPem($owner),kid($owner),$artifact,$folder,$now);}
$review=managerAuthorize($ciRaw,$decision);
check($review['package']['package_type']==='manager'&&$review['package']['approval_sha256']===hash('sha256',$decision)&&$review['rollout']['customers']===['fixture-customer'],'exact accepted manager bytes and independent owner pilot scope');
deny(fn()=>managerAuthorize($ciRaw,PosPublisherReview::sign($d,$other)),'wrong manager owner key denied');
$bad=$ci;$bad['native_conclusion']='failure';$badCi=PosPublisherReview::sign($bad,$reviewer);$badD=$d;$badD['ci_sha256']=hash('sha256',$badCi);
deny(fn()=>managerAuthorize($badCi,PosPublisherReview::sign($badD,$owner)),'failed native manager CI cannot authorize manager');
$badD=$d;$badD['compatibility']['manager_min']='0.0.0';deny(fn()=>managerAuthorize($ciRaw,PosPublisherReview::sign($badD,$owner)),'manager base must equal actual tested version');
$badD=$d;$badD['compatibility']['runtime_max']['php']='8.4.30';deny(fn()=>managerAuthorize($ciRaw,PosPublisherReview::sign($badD,$owner)),'manager owner cannot broaden untested runtime');
$badD=$d;$badD['compatibility']['schema_to']++;deny(fn()=>managerAuthorize($ciRaw,PosPublisherReview::sign($badD,$owner)),'manager update cannot migrate application schema');
$badD=$d;$badD['visibility']='public';deny(fn()=>managerAuthorize($ciRaw,PosPublisherReview::sign($badD,$owner)),'Beta manager cannot be publicly distributed');
$stable=$d;$stable['domain']='stable';$stable['visibility']='public';$stable['rollout']=['mode'=>'all','customers'=>[]];deny(fn()=>managerAuthorize($ciRaw,PosPublisherReview::sign($stable,$owner)),'Stable manager requires separate exact signed Beta acceptance');
$b=['format'=>1,'kind'=>'pos-manager-beta-acceptance','release_id'=>$m['id'],'archive_sha256'=>$m['archive_sha256'],'manifest_sha256'=>$proof['manifest_sha256'],'artifact_sha256'=>$ci['artifact']['sha256'],'ci_sha256'=>hash('sha256',$ciRaw),'accepted_at'=>$now-10,'result_sha256'=>str_repeat('b',64)];
$bp=PosPublisherReview::sign($b,$owner);$stable['beta_acceptance_sha256']=hash('sha256',$bp);$rs=managerAuthorize($ciRaw,PosPublisherReview::sign($stable,$owner),$bp);
check($rs['package']['visibility']==='public'&&$rs['package']['archive_sha256']===$review['package']['archive_sha256'],'Stable manager retains exact accepted Beta bytes');
$badBeta=$b;$badBeta['manifest_sha256']=str_repeat('0',64);$badProof=PosPublisherReview::sign($badBeta,$owner);$stable['beta_acceptance_sha256']=hash('sha256',$badProof);deny(fn()=>managerAuthorize($ciRaw,PosPublisherReview::sign($stable,$owner),$badProof),'different Beta manager manifest denied');
$pkg=PosUpdateTrust::sign($review['package'],$pk);
$cat=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>3,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+3600,'packages'=>[['release_id'=>$m['id'],'package_type'=>'manager','sequence'=>$m['sequence'],'visibility'=>'private','envelope_sha256'=>hash('sha256',$pkg),'archive_bytes'=>$m['archive_bytes'],'archive_sha256'=>$m['archive_sha256']]]],$ck);
$result=PosManagerPublisherReview::publication($review,$root,$anchor,$cat,$pkg,$folder,$now);
check($result['package']['package_type']==='manager'&&$result['decision_sha256']===hash('sha256',$decision),'independent manager package and catalog signatures bind decision');
put($folder.'/manager-acceptance.json',can(array_replace($proof,['native_run_id'=>9999])));deny(fn()=>managerAuthorize($ciRaw,$decision),'modified tested manager acceptance file denied');
// Even a new exact artifact and correctly signed CI/owner records cannot authorize if a required safety check failed.
$badProof=$proof;$badProof['checks']['db_grants_preserved']=false;put($folder.'/manager-acceptance.json',can($badProof));archiveManagerProof($folder,$artifact);clearstatcache();
$bad=$ci;$bad['artifact']['bytes']=filesize($artifact);$bad['artifact']['sha256']=hash_file('sha256',$artifact);$badCi=PosPublisherReview::sign($bad,$reviewer);$badD=$d;$badD['ci_sha256']=hash('sha256',$badCi);$badD['acceptance_sha256']=hash_file('sha256',$folder.'/manager-acceptance.json');
deny(fn()=>managerAuthorize($badCi,PosPublisherReview::sign($badD,$owner)),'failed logical DB/privilege evidence cannot be signed into manager approval');
$labProof=array_replace($proof,['base_origin'=>'lab_fixture']);put($folder.'/manager-acceptance.json',can($labProof));archiveManagerProof($folder,$artifact);clearstatcache();
$labCi=$ci;$labCi['artifact']['bytes']=filesize($artifact);$labCi['artifact']['sha256']=hash_file('sha256',$artifact);$labRaw=PosPublisherReview::sign($labCi,$reviewer);$labD=$d;$labD['ci_sha256']=hash('sha256',$labRaw);$labD['acceptance_sha256']=hash_file('sha256',$folder.'/manager-acceptance.json');
deny(fn()=>managerAuthorize($labRaw,PosPublisherReview::sign($labD,$owner)),'native same-source lab fixture cannot authorize a commercial manager');
$sameProof=array_replace($proof,['base_commit'=>$m['commit']]);put($folder.'/manager-acceptance.json',can($sameProof));archiveManagerProof($folder,$artifact);clearstatcache();
$sameCi=$ci;$sameCi['artifact']['bytes']=filesize($artifact);$sameCi['artifact']['sha256']=hash_file('sha256',$artifact);$sameRaw=PosPublisherReview::sign($sameCi,$reviewer);$sameD=$d;$sameD['ci_sha256']=hash('sha256',$sameRaw);$sameD['acceptance_sha256']=hash_file('sha256',$folder.'/manager-acceptance.json');
deny(fn()=>managerAuthorize($sameRaw,PosPublisherReview::sign($sameD,$owner)),'same commit as candidate not accepted as real prior base even with independently signed evidence');
$changedBootstrap=array_replace($proof,['target_bootstrap_sha256'=>str_repeat('7',64)]);put($folder.'/manager-acceptance.json',can($changedBootstrap));archiveManagerProof($folder,$artifact);clearstatcache();
$bootCi=$ci;$bootCi['artifact']['bytes']=filesize($artifact);$bootCi['artifact']['sha256']=hash_file('sha256',$artifact);$bootRaw=PosPublisherReview::sign($bootCi,$reviewer);$bootD=$d;$bootD['ci_sha256']=hash('sha256',$bootRaw);$bootD['acceptance_sha256']=hash_file('sha256',$folder.'/manager-acceptance.json');
deny(fn()=>managerAuthorize($bootRaw,PosPublisherReview::sign($bootD,$owner)),'changed fixed bootstrap cannot qualify as ordinary manager-only update');
echo 'Manager publisher review: '.($n-$before).' additional checks passed.'.PHP_EOL;
