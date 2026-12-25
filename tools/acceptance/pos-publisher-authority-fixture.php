<?php
declare(strict_types=1);
// Ephemeral TEST-only public artifacts. Never persist a fixture private key.
require __DIR__.'/pos-publisher-review.php';
if($argc!==2||!is_dir($argv[1]))throw new RuntimeException('Fixture output required');
$dest=$argv[1];$neutral=PosApplicationPackage::build($src,'1.0.1',$sha,2,$out,$epoch+30);$build=$neutral['directory'];
$artifact=$root.'/neutral.zip';$z=new ZipArchive();$z->open($artifact,ZipArchive::CREATE|ZipArchive::EXCL);
foreach(['build-evidence.json','manifest.json','release.zip','sbom.cdx.json'] as $name){$z->addFile($build.'/'.$name,$name);$z->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100600<<16);}$z->close();
$ci['artifact']['sha256']=digest($artifact);$ci['artifact']['bytes']=filesize($artifact);$ciSigned=PosPublisherReview::sign($ci,$reviewer);
$decision['ci_sha256']=hash('sha256',$ciSigned);
foreach(['archive_sha256'=>'release.zip','file_manifest_sha256'=>'manifest.json','build_evidence_sha256'=>'build-evidence.json','sbom_sha256'=>'sbom.cdx.json'] as $k=>$name)$decision[$k]=digest($build.'/'.$name);
$decision['rollout']=['mode'=>'pilot','customers'=>['customer-test-1']];
$decision['compatibility']['from_sequence_min']=1;$decision['compatibility']['from_sequence_max']=1;
$decision['domain']='beta';$decision['visibility']='private';$decision['beta_acceptance_sha256']=null;
$betaDecision=PosPublisherReview::sign($decision,$owner);
$b=authorized($ciSigned,$betaDecision,null,$artifact,$build);
$betaAccept=['format'=>1,'kind'=>'pos-beta-acceptance','source_commit'=>$sha,'archive_sha256'=>$b['package']['archive_sha256'],'artifact_sha256'=>digest($artifact),'beta_release_id'=>$b['package']['release_id'],'ci_sha256'=>hash('sha256',$ciSigned),'accepted_at'=>$now,'result_sha256'=>str_repeat('f',64)];
$betaProof=PosPublisherReview::sign($betaAccept,$owner);
$decision['domain']='stable';$decision['issued_at']=$now;$decision['rollout']=['mode'=>'all','customers'=>[]];$decision['beta_acceptance_sha256']=hash('sha256',$betaProof);
$stableDecision=PosPublisherReview::sign($decision,$owner);
$s=authorized($ciSigned,$stableDecision,$betaProof,$artifact,$build);
put($dest.'/ci.json',$ciSigned);put($dest.'/beta-decision.json',$betaDecision);put($dest.'/stable-decision.json',$stableDecision);put($dest.'/beta-proof.json',$betaProof);
put($dest.'/review.pem',pem($reviewer));put($dest.'/owner.pem',pem($owner));copy($artifact,$dest.'/artifact.zip');
foreach(['release.zip','manifest.json','build-evidence.json','sbom.cdx.json'] as $f)copy($build.'/'.$f,$dest.'/'.$f);
// All runtime bytes and native evidence in this fixture are synthetic;
// the production reviewer requires the separate genuine native CI artifact.
require_once dirname(__DIR__).'/deployment/PosRuntimePublisherReview.php';
$vendor=$root.'/runtime-vendor';$runtimeOut=$root.'/runtime-out';mkdir($runtimeOut);
$inventory=[];
foreach(['php/php.exe','php/php8ts.dll','php/php8apache2_4.dll','php/ext/php_mysqli.dll','php/ext/php_intl.dll','php/ext/php_openssl.dll','php/ext/php_mbstring.dll','php/ext/php_zip.dll','php/license.txt'] as $f){
    put($vendor.'/'.$f,'synthetic runtime fixture '.$f);
    $inventory[]=['path'=>$f,'sha256'=>digest($vendor.'/'.$f),'bytes'=>filesize($vendor.'/'.$f)];
}
put($vendor.'/runtime-manifest.json',canonical(['format'=>1,'files'=>$inventory]));
$runtimeCommit=str_repeat('e',40);
$runtimeBuilt=PosRuntimePackage::build($vendor,digest($vendor.'/runtime-manifest.json'),['php'=>['from'=>'8.4.28','to'=>'8.4.29','vendor_source'=>'https://downloads.php.net/~windows/releases/archives/php-8.4.29-Win32-vs17-x64.zip','vendor_sha256'=>str_repeat('a',64),'license'=>'https://www.php.net/license/']],'2.0.0',$runtimeCommit,2,$runtimeOut,$epoch);
$runtimeFolder=$runtimeBuilt['directory'];$runtimeManifest=PosRuntimePackage::inspect($runtimeFolder.'/release.zip',$runtimeFolder.'/manifest.json');
$acceptance=['format'=>1,'commit'=>$runtimeCommit,'manifest_sha256'=>digest($runtimeFolder.'/manifest.json'),'archive_sha256'=>$runtimeManifest['archive_sha256'],'native_run_id'=>7001,'components'=>['php'=>['from'=>'8.4.28','to'=>'8.4.29','actual_vendor'=>true,'health'=>true,'rollback'=>true,'finance'=>true,'restart_policy'=>false,'already_compatible'=>false]]];
put($runtimeFolder.'/runtime-acceptance.json',canonical($acceptance));
$runtimeArtifact=$root.'/runtime-outer.zip';$outerZip=new ZipArchive();if($outerZip->open($runtimeArtifact,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('Fixture runtime archive failed');
foreach(['manifest.json','release.zip','runtime-acceptance.json'] as $f){$outerZip->addFile($runtimeFolder.'/'.$f,$f);$outerZip->setExternalAttributesName($f,ZipArchive::OPSYS_UNIX,0100600<<16);}if(!$outerZip->close())throw new RuntimeException('Fixture runtime archive failed');
$runtimeCi=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-runtime-ci-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$runtimeCommit,'verified_at'=>$now,'native_run_id'=>7001,'native_job_id'=>7002,'native_conclusion'=>'success','foundation_run_id'=>7003,'foundation_conclusion'=>'success','artifact'=>['id'=>7004,'run_id'=>7001,'name'=>'pos-runtime-review-candidate-'.$runtimeCommit.'-php','bytes'=>filesize($runtimeArtifact),'sha256'=>digest($runtimeArtifact),'expires_at'=>$now+3600]],$reviewer);
$rt=['apache'=>'2.4.71','php'=>'8.4.28','mariadb'=>'11.8.8','vc'=>'14.51.0.0'];$schema=20261224030000;
$rd=['format'=>1,'kind'=>'pos-runtime-owner-decision','ci_sha256'=>hash('sha256',$runtimeCi),'source_commit'=>$runtimeCommit,'release_id'=>$runtimeManifest['id'],'archive_sha256'=>$acceptance['archive_sha256'],'manifest_sha256'=>$acceptance['manifest_sha256'],'acceptance_sha256'=>digest($runtimeFolder.'/runtime-acceptance.json'),'domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Synthetic independent runtime fixture','compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'2.0.0','manager_max'=>'2.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1],'rollout'=>['mode'=>'pilot','customers'=>['customer-test-1']],'beta_acceptance_sha256'=>null];
$rDecision=PosPublisherReview::sign($rd,$owner);
$rv=PosRuntimePublisherReview::authorize($runtimeCi,$rDecision,null,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$runtimeArtifact,$runtimeFolder,$now);
$runtimeBetaProof=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-runtime-beta-acceptance','release_id'=>$runtimeManifest['id'],'archive_sha256'=>$acceptance['archive_sha256'],'manifest_sha256'=>$acceptance['manifest_sha256'],'artifact_sha256'=>digest($runtimeArtifact),'ci_sha256'=>hash('sha256',$runtimeCi),'accepted_at'=>$now,'result_sha256'=>str_repeat('b',64)],$owner);
$runtimeStableDecision=$rd;$runtimeStableDecision['domain']='stable';$runtimeStableDecision['issued_at']=$now;$runtimeStableDecision['rollout']=['mode'=>'all','customers'=>[]];$runtimeStableDecision['beta_acceptance_sha256']=hash('sha256',$runtimeBetaProof);
$runtimeStableSigned=PosPublisherReview::sign($runtimeStableDecision,$owner);
$rvStable=PosRuntimePublisherReview::authorize($runtimeCi,$runtimeStableSigned,$runtimeBetaProof,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$runtimeArtifact,$runtimeFolder,$now);
put($dest.'/runtime-stable-decision.json',$runtimeStableSigned);put($dest.'/runtime-beta-proof.json',$runtimeBetaProof);
$rOther=$rd;$rOther['rollout']['customers']=['customer-test-2'];$rOtherDecision=PosPublisherReview::sign($rOther,$owner);
$rvOther=PosRuntimePublisherReview::authorize($runtimeCi,$rOtherDecision,null,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$runtimeArtifact,$runtimeFolder,$now);
put($dest.'/runtime-ci.json',$runtimeCi);put($dest.'/runtime-decision.json',$rDecision);put($dest.'/runtime-other-decision.json',$rOtherDecision);copy($runtimeArtifact,$dest.'/runtime-artifact.zip');
foreach(['manifest.json','release.zip','runtime-acceptance.json'] as $f)copy($runtimeFolder.'/'.$f,$dest.'/runtime-'.$f);
foreach(['beta'=>$b,'stable'=>$s] as $domain=>$v){
 $rootKeys=[fixtureKey()];if($domain==='stable')$rootKeys[]=fixtureKey();$catKey=fixtureKey();$packKey=fixtureKey();
 $keys=array_merge($rootKeys,[$catKey,$packKey]);
 $rootMeta=['format'=>1,'kind'=>'root','product'=>'pos','domain'=>$domain,'version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,
 'keys'=>array_map(static fn($k)=>['id'=>kid($k),'pem'=>pem($k)],$keys),'roles'=>['root'=>['keyids'=>array_map('kid',$rootKeys),'threshold'=>count($rootKeys)],'catalog'=>['keyids'=>[kid($catKey)],'threshold'=>1],'package'=>['keyids'=>[kid($packKey)],'threshold'=>1]]];
 $rootRaw=null;foreach($rootKeys as $k)$rootRaw=PosUpdateTrust::sign($rootMeta,$k,$rootRaw);
 $pkg=PosUpdateTrust::sign($v['package'],$packKey);
 $catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>$domain,'version'=>1,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+1800,'packages'=>[PosApplicationPackage::catalogEntry($pkg)]],$catKey);
 put($dest.'/'.$domain.'-root.json',$rootRaw);put($dest.'/'.$domain.'-package.json',$pkg);put($dest.'/'.$domain.'-catalog.json',$catalog);
 // Same sequence, different signed envelope must not overwrite prior client identity.
 if($domain==='beta'){
   $ec=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>$domain,'version'=>2,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+1800,'packages'=>[PosApplicationPackage::catalogEntry($pkg)]],$catKey);
   $extension=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-scope-expansion','package_release_id'=>$v['package']['release_id'],'original_decision_sha256'=>hash('sha256',$betaDecision),'prior_catalog_sha256'=>hash('sha256',$catalog),'new_catalog_sha256'=>hash('sha256',$ec),'package_envelope_sha256'=>hash('sha256',$pkg),'scope'=>'all','issued_at'=>$now-5,'expires_at'=>$now+1800],$owner);
   put($dest.'/expand-extension.json',$extension);put($dest.'/expand-catalog.json',$ec);
   $rpkg=PosUpdateTrust::sign($rv['package'],$packKey);
   $rpkgOther=PosUpdateTrust::sign($rvOther['package'],$packKey);
   $runtimeEntry=static fn($env)=>array_intersect_key(PosUpdateTrust::payload($env),array_flip(['release_id','package_type','sequence','visibility','archive_bytes','archive_sha256']))+['envelope_sha256'=>hash('sha256',$env)];
   $entries=[PosApplicationPackage::catalogEntry($pkg),$runtimeEntry($rpkg)];
   $aggregateMeta=['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>3,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+1800,'packages'=>$entries];
   $aggregateCatalog=PosUpdateTrust::sign($aggregateMeta,$catKey);
   put($dest.'/runtime-package.json',$rpkg);put($dest.'/runtime-other-package.json',$rpkgOther);put($dest.'/aggregate-catalog.json',$aggregateCatalog);
   $mixed=$aggregateMeta;$mixed['packages'][1]=$runtimeEntry($rpkgOther);
   put($dest.'/mixed-scope-catalog.json',PosUpdateTrust::sign($mixed,$catKey));
   $omit=$aggregateMeta;$omit['version']=5;$omit['packages']=[$entries[0]];
   put($dest.'/omit-runtime-catalog.json',PosUpdateTrust::sign($omit,$catKey));
   $omit['version']=6;$omit['packages']=[$entries[1]];
   put($dest.'/omit-application-catalog.json',PosUpdateTrust::sign($omit,$catKey));
   $aggregateMeta['version']=4;$expandedAggregate=PosUpdateTrust::sign($aggregateMeta,$catKey);
   put($dest.'/aggregate-expand-catalog.json',$expandedAggregate);
   foreach([['application',$v,$betaDecision,$pkg],['runtime',$rv,$rDecision,$rpkg]] as [$kind,$review,$originalDecision,$envelope]){
     $proof=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-scope-expansion','package_release_id'=>$review['package']['release_id'],'original_decision_sha256'=>hash('sha256',$originalDecision),'prior_catalog_sha256'=>hash('sha256',$aggregateCatalog),'new_catalog_sha256'=>hash('sha256',$expandedAggregate),'package_envelope_sha256'=>hash('sha256',$envelope),'scope'=>'all','issued_at'=>$now-5,'expires_at'=>$now+1800],$owner);
     put($dest.'/aggregate-expand-'.$kind.'.json',$proof);
   }

 }else{
   $runtimeStablePkg=PosUpdateTrust::sign($rvStable['package'],$packKey);
   $runtimeStableEntry=array_intersect_key($rvStable['package'],array_flip(['release_id','package_type','sequence','visibility','archive_bytes','archive_sha256']))+['envelope_sha256'=>hash('sha256',$runtimeStablePkg)];
   $stableAggregate=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'stable','version'=>2,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+1800,'packages'=>[PosApplicationPackage::catalogEntry($pkg),$runtimeStableEntry]],$catKey);
   put($dest.'/runtime-stable-package.json',$runtimeStablePkg);put($dest.'/stable-aggregate-catalog.json',$stableAggregate);
 }
}
put($dest.'/pins.json',canonical(['review_pin'=>kid($reviewer),'owner_pin'=>kid($owner),'beta_root_pin'=>digest($dest.'/beta-root.json'),'stable_root_pin'=>digest($dest.'/stable-root.json'),'now'=>$now]));
