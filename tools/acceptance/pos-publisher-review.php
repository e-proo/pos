<?php

declare(strict_types=1);

// Reuse the isolated unsigned application fixture and its regression suite.
require __DIR__.'/pos-application-package.php';
require dirname(__DIR__).'/deployment/PosPublisherReview.php';
$beforePublisherCount=$count;$build=$p['directory'];$artifact=$root.'/ci-candidate.zip';
$zip=new ZipArchive();if($zip->open($artifact,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('Fixture archive failed');
foreach(['build-evidence.json','manifest.json','release.zip','sbom.cdx.json'] as $name){$zip->addFile($build.'/'.$name,$name);$zip->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100600<<16);}if(!$zip->close())throw new RuntimeException('Fixture archive failed');
$reviewer=fixtureKey();$owner=fixtureKey();$other=fixtureKey();
$php=['8.2','8.3','8.4','8.5'];$matrix=[];$style=[];$lint=['Rector'];
foreach($php as $v){foreach(['mariadb:10.6','mariadb:10.11','mysql:8.0','mysql:8.4'] as $db)$matrix[]="PHP $v / $db Tests";$style[]="PHP $v Style (no new legacy debt)";$lint[]="PHP Lint $v";}
$required=['.github/workflows/phpunit.yml'=>$matrix,'.github/workflows/main.yml'=>$style,'.github/workflows/php-linter.yml'=>$lint,'.github/workflows/pos-windows-deployment.yml'=>['package-and-journal (windows-latest)','package-and-journal (ubuntu-24.04)'],'.github/workflows/pos-native-windows-integration.yml'=>['native-install'],'.github/workflows/pos-update-gateway.yml'=>['isolated-gateway'],'.github/workflows/build-release.yml'=>['Build','Validate Docker Image (no registry publication)']];
$checks=[];$runId=100;$jobId=1000;
foreach($required as $path=>$names){$jobs=[];foreach($names as $name)$jobs[]=['id'=>++$jobId,'name'=>$name,'conclusion'=>'success'];$checks[]=['path'=>$path,'run_id'=>++$runId,'attempt'=>1,'jobs'=>$jobs];}
$ci=['format'=>1,'kind'=>'pos-ci-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$sha,'verified_at'=>$now,'artifact'=>['id'=>9001,'run_id'=>$runId,'name'=>'pos-unsigned-candidate-'.$sha,'sha256'=>digest($artifact),'bytes'=>filesize($artifact),'expires_at'=>$now+3600],'checks'=>$checks];
$ciSigned=PosPublisherReview::sign($ci,$reviewer);
$decision=PosUpdateTrust::decodeCanonical(file_get_contents($approval));
$decision['kind']='pos-owner-decision';$decision['ci_sha256']=hash('sha256',$ciSigned);$decision['rollout']=['mode'=>'pilot','customers'=>['customer-test-1']];$decision['beta_acceptance_sha256']=null;
$ownerSigned=PosPublisherReview::sign($decision,$owner);
function authorized(string $ci,string $decision,?string $beta=null,?string $archive=null,?string $folder=null):array{
    global $reviewer,$owner,$artifact,$build,$now;
    return PosPublisherReview::authorize($ci,$decision,$beta,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$archive??$artifact,$folder??$build,$now);
}
$beta=authorized($ciSigned,$ownerSigned);
check($beta['package']['approval_sha256']===hash('sha256',$ownerSigned)&&$beta['package']['archive_sha256']===digest($build.'/release.zip')&&$beta['rollout']['customers']===['customer-test-1'],'owner approval binds exact CI artifact, archive and pilot scope');
deny(fn()=>authorized($ciSigned,PosPublisherReview::sign($decision,$other)),'wrong owner approval key refused');
deny(fn()=>authorized($ownerSigned,$ownerSigned),'owner decision cannot substitute CI evidence');
deny(fn()=>PosPublisherReview::authorize($ciSigned,$ownerSigned,null,pem($owner),kid($owner),pem($owner),kid($owner),$artifact,$build,$now),'reviewer and owner keys must be distinct');
$bad=$ci;$bad['checks'][0]['jobs'][0]['conclusion']='failure';$wrong=PosPublisherReview::sign($bad,$reviewer);$d=$decision;$d['ci_sha256']=hash('sha256',$wrong);
deny(fn()=>authorized($wrong,PosPublisherReview::sign($d,$owner)),'signed but failed CI job rejected');
$bad=$ci;array_pop($bad['checks'][0]['jobs']);$wrong=PosPublisherReview::sign($bad,$reviewer);$d=$decision;$d['ci_sha256']=hash('sha256',$wrong);
deny(fn()=>authorized($wrong,PosPublisherReview::sign($d,$owner)),'missing PHP matrix job rejected');
$d=$decision;$d['archive_sha256']=str_repeat('0',64);deny(fn()=>authorized($ciSigned,PosPublisherReview::sign($d,$owner)),'wrong exact archive digest rejected');
$otherArtifact=$root.'/bad-artifact.zip';copy($artifact,$otherArtifact);file_put_contents($otherArtifact,'extra',FILE_APPEND);deny(fn()=>authorized($ciSigned,$ownerSigned,null,$otherArtifact),'wrong downloaded candidate artifact rejected');
$d=$decision;$d['domain']='stable';$d['visibility']='private';$d['rollout']=['mode'=>'all','customers'=>[]];deny(fn()=>authorized($ciSigned,PosPublisherReview::sign($d,$owner)),'Stable cannot bypass signed Beta acceptance');
$betaAccept=['format'=>1,'kind'=>'pos-beta-acceptance','source_commit'=>$sha,'archive_sha256'=>$beta['package']['archive_sha256'],'artifact_sha256'=>$ci['artifact']['sha256'],'beta_release_id'=>$beta['package']['release_id'],'ci_sha256'=>hash('sha256',$ciSigned),'accepted_at'=>$now-10,'result_sha256'=>str_repeat('f',64)];
$betaProof=PosPublisherReview::sign($betaAccept,$owner);$d['beta_acceptance_sha256']=hash('sha256',$betaProof);$stable=authorized($ciSigned,PosPublisherReview::sign($d,$owner),$betaProof);
check($stable['package']['domain']==='stable'&&$stable['package']['archive_sha256']===$beta['package']['archive_sha256']&&$stable['package']['file_manifest_sha256']===$beta['package']['file_manifest_sha256']&&$stable['package']['approval_sha256']!==$beta['package']['approval_sha256'],'Stable promotion preserves exact Beta archive bytes with separate signed approval');
$badBeta=$betaAccept;$badBeta['archive_sha256']=str_repeat('c',64);$wrongBeta=PosPublisherReview::sign($badBeta,$owner);$d['beta_acceptance_sha256']=hash('sha256',$wrongBeta);
deny(fn()=>authorized($ciSigned,PosPublisherReview::sign($d,$owner),$wrongBeta),'Stable promotion rejects different Beta bytes');
$d=$decision;$d['visibility']='public';deny(fn()=>authorized($ciSigned,PosPublisherReview::sign($d,$owner)),'Beta cannot become public');
$d=$decision;$d['rollout']=['mode'=>'pilot','customers'=>['customer-test-1','customer-test-1']];deny(fn()=>authorized($ciSigned,PosPublisherReview::sign($d,$owner)),'duplicate pilot allocation rejected');
echo 'Publisher review acceptance: '.($count-$beforePublisherCount).' checks passed.'.PHP_EOL;
