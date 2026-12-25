<?php

declare(strict_types=1);
require __DIR__.'/pos-runtime-package.php';
require dirname(__DIR__).'/deployment/PosRuntimePublisherReview.php';
$before=$n;$folder=$r.'/runtime-review';mkdir($folder);
copy($archive,$folder.'/release.zip');copy($manifest,$folder.'/manifest.json');
$native=['format'=>1,'commit'=>$commit,'manifest_sha256'=>hash_file('sha256',$folder.'/manifest.json'),'archive_sha256'=>hash_file('sha256',$folder.'/release.zip'),'native_run_id'=>7001,'components'=>['php'=>['from'=>'8.4.28','to'=>'8.4.29','actual_vendor'=>true,'health'=>true,'rollback'=>true,'finance'=>true,'restart_policy'=>false,'already_compatible'=>false]]];
put($folder.'/runtime-acceptance.json',can($native));
$artifact=$r.'/runtime-ci.zip';$z=new ZipArchive();if($z->open($artifact,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('CI fixture ZIP failed');
foreach(['manifest.json','release.zip','runtime-acceptance.json'] as $f){$z->addFile($folder.'/'.$f,$f);$z->setExternalAttributesName($f,ZipArchive::OPSYS_UNIX,0100600<<16);}$z->close();
$reviewer=keyPair();$owner=keyPair();$other=keyPair();
$ci=['format'=>1,'kind'=>'pos-runtime-ci-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$commit,'verified_at'=>$now,'native_run_id'=>7001,'native_job_id'=>7002,'native_conclusion'=>'success','foundation_run_id'=>7003,'foundation_conclusion'=>'success','artifact'=>['id'=>7004,'run_id'=>7001,'name'=>'pos-runtime-review-candidate-'.$commit.'-php','bytes'=>filesize($artifact),'sha256'=>hash_file('sha256',$artifact),'expires_at'=>$now+3600]];
$ciRaw=PosPublisherReview::sign($ci,$reviewer);
$d=['format'=>1,'kind'=>'pos-runtime-owner-decision','ci_sha256'=>hash('sha256',$ciRaw),'source_commit'=>$commit,'release_id'=>$m['id'],'archive_sha256'=>$native['archive_sha256'],'manifest_sha256'=>$native['manifest_sha256'],'acceptance_sha256'=>hash_file('sha256',$folder.'/runtime-acceptance.json'),'domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Fixture independently signed runtime review','compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'2.0.0','manager_max'=>'2.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1],'rollout'=>['mode'=>'pilot','customers'=>['fixture-customer']],'beta_acceptance_sha256'=>null];
$decision=PosPublisherReview::sign($d,$owner);
function runtimeAuthorize(string $ci,string $d,?string $beta=null):array{global $reviewer,$owner,$artifact,$folder,$now;return PosRuntimePublisherReview::authorize($ci,$d,$beta,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$artifact,$folder,$now);}
$review=runtimeAuthorize($ciRaw,$decision);
check($review['package']['package_type']==='runtime'&&$review['package']['approval_sha256']===hash('sha256',$decision)&&$review['rollout']['customers']===['fixture-customer'],'native runtime CI and independent owner decision bind exact package/scope');
deny(fn()=>runtimeAuthorize($ciRaw,PosPublisherReview::sign($d,$other)),'wrong owner key refused');
$bad=$ci;$bad['native_conclusion']='failure';$badCi=PosPublisherReview::sign($bad,$reviewer);$badD=$d;$badD['ci_sha256']=hash('sha256',$badCi);
deny(fn()=>runtimeAuthorize($badCi,PosPublisherReview::sign($badD,$owner)),'failed native CI cannot authorize runtime');
$badD=$d;$badD['compatibility']['runtime_max']['php']='8.4.29';deny(fn()=>runtimeAuthorize($ciRaw,PosPublisherReview::sign($badD,$owner)),'runtime package selected base must be exact');
$badD=$d;$badD['compatibility']['schema_to']++;deny(fn()=>runtimeAuthorize($ciRaw,PosPublisherReview::sign($badD,$owner)),'runtime update cannot migrate application schema');
$badD=$d;$badD['visibility']='public';deny(fn()=>runtimeAuthorize($ciRaw,PosPublisherReview::sign($badD,$owner)),'Beta runtime cannot be published publicly');
$stable=$d;$stable['domain']='stable';$stable['visibility']='public';$stable['rollout']=['mode'=>'all','customers'=>[]];deny(fn()=>runtimeAuthorize($ciRaw,PosPublisherReview::sign($stable,$owner)),'Stable runtime requires signed exact Beta acceptance');
$b=['format'=>1,'kind'=>'pos-runtime-beta-acceptance','release_id'=>$m['id'],'archive_sha256'=>$m['archive_sha256'],'manifest_sha256'=>$native['manifest_sha256'],'artifact_sha256'=>$ci['artifact']['sha256'],'ci_sha256'=>hash('sha256',$ciRaw),'accepted_at'=>$now-10,'result_sha256'=>str_repeat('b',64)];
$bp=PosPublisherReview::sign($b,$owner);$stable['beta_acceptance_sha256']=hash('sha256',$bp);$rs=runtimeAuthorize($ciRaw,PosPublisherReview::sign($stable,$owner),$bp);
check($rs['package']['visibility']==='public'&&$rs['package']['archive_sha256']===$review['package']['archive_sha256']&&$rs['package']['file_manifest_sha256']===$review['package']['file_manifest_sha256'],'Stable may be public only with exactly accepted Beta bytes');
$badBeta=$b;$badBeta['manifest_sha256']=str_repeat('0',64);$badProof=PosPublisherReview::sign($badBeta,$owner);$stable['beta_acceptance_sha256']=hash('sha256',$badProof);deny(fn()=>runtimeAuthorize($ciRaw,PosPublisherReview::sign($stable,$owner),$badProof),'altered Beta manifest refused');
$pkg=PosUpdateTrust::sign($review['package'],$pk);
$cat=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>1,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+3600,'packages'=>[['release_id'=>$m['id'],'package_type'=>'runtime','sequence'=>$m['sequence'],'visibility'=>'private','envelope_sha256'=>hash('sha256',$pkg),'archive_bytes'=>$m['archive_bytes'],'archive_sha256'=>$m['archive_sha256']]]],$ck);
$result=PosRuntimePublisherReview::publication($review,$root,$anchor,$cat,$pkg,$folder,$now);
check($result['package']['package_type']==='runtime'&&$result['decision_sha256']===hash('sha256',$decision),'publication verification requires independently signed runtime package and catalog');
put($folder.'/runtime-acceptance.json',can(array_replace($native,['native_run_id'=>9999])));deny(fn()=>runtimeAuthorize($ciRaw,$decision),'changing exact native acceptance bytes after CI refused');
echo 'Runtime publisher review: '.($n-$before).' additional checks passed.'.PHP_EOL;
