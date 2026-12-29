<?php
declare(strict_types=1);
// Ephemeral TEST-only public artifacts. Never persist a fixture private key.
require __DIR__.'/pos-publisher-review.php';
if(($argc!==2&&($argc!==3||!in_array($argv[2],['staging','private-pilot'],true)))||!is_dir($argv[1]))throw new RuntimeException('Fixture output required');
$fixturePrivatePilot=$argc===3&&$argv[2]==='private-pilot';
$fixtureCustomerPrefix=$argc===3?'stg-':'';
$fixtureBetaCustomer=$fixturePrivatePilot?'stg-pilot-'.str_repeat('d',16):$fixtureCustomerPrefix.'customer-test-1';
$fixtureStableRollout=$fixturePrivatePilot?['mode'=>'pilot','customers'=>['stable-test']]:['mode'=>'all','customers'=>[]];
$dest=$argv[1];$neutral=PosApplicationPackage::build($src,'1.0.1',$sha,2,$out,$epoch+30);$build=$neutral['directory'];
$artifact=$root.'/neutral.zip';$z=new ZipArchive();$z->open($artifact,ZipArchive::CREATE|ZipArchive::EXCL);
foreach(['build-evidence.json','manifest.json','release.zip','sbom.cdx.json'] as $name){$z->addFile($build.'/'.$name,$name);$z->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100600<<16);}$z->close();
$ci['artifact']['sha256']=digest($artifact);$ci['artifact']['bytes']=filesize($artifact);$ciSigned=PosPublisherReview::sign($ci,$reviewer);
$decision['ci_sha256']=hash('sha256',$ciSigned);
foreach(['archive_sha256'=>'release.zip','file_manifest_sha256'=>'manifest.json','build_evidence_sha256'=>'build-evidence.json','sbom_sha256'=>'sbom.cdx.json'] as $k=>$name)$decision[$k]=digest($build.'/'.$name);
$decision['rollout']=['mode'=>'pilot','customers'=>[$fixtureBetaCustomer]];
$decision['compatibility']['from_sequence_min']=1;$decision['compatibility']['from_sequence_max']=1;
$decision['domain']='beta';$decision['visibility']='private';$decision['beta_acceptance_sha256']=null;
$betaDecision=PosPublisherReview::sign($decision,$owner);
$b=authorized($ciSigned,$betaDecision,null,$artifact,$build);
$betaAccept=['format'=>1,'kind'=>'pos-beta-acceptance','source_commit'=>$sha,'archive_sha256'=>$b['package']['archive_sha256'],'artifact_sha256'=>digest($artifact),'beta_release_id'=>$b['package']['release_id'],'ci_sha256'=>hash('sha256',$ciSigned),'accepted_at'=>$now,'result_sha256'=>str_repeat('f',64)];
$betaProof=PosPublisherReview::sign($betaAccept,$owner);
$decision['domain']='stable';$decision['issued_at']=$now;$decision['rollout']=$fixtureStableRollout;$decision['beta_acceptance_sha256']=hash('sha256',$betaProof);
$stableDecision=PosPublisherReview::sign($decision,$owner);
$s=authorized($ciSigned,$stableDecision,$betaProof,$artifact,$build);
if($fixturePrivatePilot){
 $wide=$decision;$wide['rollout']=['mode'=>'all','customers'=>[]];$wideDecision=PosPublisherReview::sign($wide,$owner);$wideStable=authorized($ciSigned,$wideDecision,$betaProof,$artifact,$build);
 $wrong=$decision;$wrong['rollout']=['mode'=>'pilot','customers'=>['other-stable-test']];$wrongDecision=PosPublisherReview::sign($wrong,$owner);$wrongStable=authorized($ciSigned,$wrongDecision,$betaProof,$artifact,$build);
 $pub=$wide;$pub['visibility']='public';$pubDecision=PosPublisherReview::sign($pub,$owner);$publicStable=authorized($ciSigned,$pubDecision,$betaProof,$artifact,$build);
 put($dest.'/stable-wide-decision.json',$wideDecision);put($dest.'/stable-wrong-decision.json',$wrongDecision);put($dest.'/stable-public-decision.json',$pubDecision);
}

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
$rd=['format'=>1,'kind'=>'pos-runtime-owner-decision','ci_sha256'=>hash('sha256',$runtimeCi),'source_commit'=>$runtimeCommit,'release_id'=>$runtimeManifest['id'],'archive_sha256'=>$acceptance['archive_sha256'],'manifest_sha256'=>$acceptance['manifest_sha256'],'acceptance_sha256'=>digest($runtimeFolder.'/runtime-acceptance.json'),'domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Synthetic independent runtime fixture','compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'2.0.0','manager_max'=>'2.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1],'rollout'=>['mode'=>'pilot','customers'=>[$fixtureBetaCustomer]],'beta_acceptance_sha256'=>null];
$rDecision=PosPublisherReview::sign($rd,$owner);
$rv=PosRuntimePublisherReview::authorize($runtimeCi,$rDecision,null,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$runtimeArtifact,$runtimeFolder,$now);
$runtimeBetaProof=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-runtime-beta-acceptance','release_id'=>$runtimeManifest['id'],'archive_sha256'=>$acceptance['archive_sha256'],'manifest_sha256'=>$acceptance['manifest_sha256'],'artifact_sha256'=>digest($runtimeArtifact),'ci_sha256'=>hash('sha256',$runtimeCi),'accepted_at'=>$now,'result_sha256'=>str_repeat('b',64)],$owner);
$runtimeStableDecision=$rd;$runtimeStableDecision['domain']='stable';$runtimeStableDecision['issued_at']=$now;$runtimeStableDecision['rollout']=$fixtureStableRollout;$runtimeStableDecision['beta_acceptance_sha256']=hash('sha256',$runtimeBetaProof);
$runtimeStableSigned=PosPublisherReview::sign($runtimeStableDecision,$owner);
$rvStable=PosRuntimePublisherReview::authorize($runtimeCi,$runtimeStableSigned,$runtimeBetaProof,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$runtimeArtifact,$runtimeFolder,$now);
put($dest.'/runtime-stable-decision.json',$runtimeStableSigned);put($dest.'/runtime-beta-proof.json',$runtimeBetaProof);
$rOther=$rd;$rOther['rollout']['customers']=[$fixtureCustomerPrefix.'customer-test-2'];$rOtherDecision=PosPublisherReview::sign($rOther,$owner);
$rvOther=PosRuntimePublisherReview::authorize($runtimeCi,$rOtherDecision,null,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$runtimeArtifact,$runtimeFolder,$now);
put($dest.'/runtime-ci.json',$runtimeCi);put($dest.'/runtime-decision.json',$rDecision);put($dest.'/runtime-other-decision.json',$rOtherDecision);copy($runtimeArtifact,$dest.'/runtime-artifact.zip');
foreach(['manifest.json','release.zip','runtime-acceptance.json'] as $f)copy($runtimeFolder.'/'.$f,$dest.'/runtime-'.$f);
// Independent synthetic manager review; no private key leaves this disposable fixture.
require_once dirname(__DIR__).'/deployment/PosManagerPublisherReview.php';
$managerSrc=$root.'/manager-source';$managerOut=$root.'/manager-out';mkdir($managerOut);
foreach(PosManagerRelease::FILES as $f)put($managerSrc.'/'.$f,'synthetic manager fixture '.$f);
$managerBase=PosManagerRelease::build($managerSrc,'1.0.0',str_repeat('9',40),1,$managerOut,$epoch);
put($managerSrc.'/windows/Get-PosWindowsStatus.ps1','synthetic manager 2');
$managerCommit=str_repeat('8',40);
$managerBuild=PosManagerRelease::build($managerSrc,'2.0.0',$managerCommit,2,$managerOut,$epoch);
$managerFolder=$managerBuild['directory'];$managerManifest=PosManagerRelease::inspect($managerFolder.'/release.zip',$managerFolder.'/manifest.json');
$managerNative=['format'=>1,'commit'=>$managerCommit,'manifest_sha256'=>digest($managerFolder.'/manifest.json'),'archive_sha256'=>$managerManifest['archive_sha256'],'native_run_id'=>7101,'base_origin'=>'approved_release','base_commit'=>str_repeat('9',40),'base_ci_sha256'=>str_repeat('1',64),'base_owner_sha256'=>str_repeat('2',64),'base_root_sha256'=>str_repeat('3',64),'base_catalog_sha256'=>str_repeat('4',64),'base_envelope_sha256'=>str_repeat('5',64),'base_bootstrap_sha256'=>str_repeat('6',64),'base_bootstrap_archive_sha256'=>str_repeat('8',64),'target_bootstrap_sha256'=>str_repeat('6',64),'base_version'=>'1.0.0','base_sequence'=>1,'base_manifest_sha256'=>$managerBase['manifest_sha256'],'base_archive_sha256'=>$managerBase['archive_sha256'],'target_version'=>'2.0.0','target_sequence'=>2,'runtime_versions'=>$rt,'schema_version'=>$schema,'checks'=>array_fill_keys(['signed_update','corrupt_denied','interrupted_recovery','replay_denied','app_requires_target','app_preserved','runtime_preserved','db_grants_preserved','lan_preserved','service_pids_preserved','http_ready'],true)];
put($managerFolder.'/manager-acceptance.json',canonical($managerNative));
$managerArtifact=$root.'/manager-outer.zip';$outerZip=new ZipArchive();if($outerZip->open($managerArtifact,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('Fixture manager archive failed');
foreach(['manifest.json','release.zip','manager-acceptance.json'] as $f){$outerZip->addFile($managerFolder.'/'.$f,$f);$outerZip->setExternalAttributesName($f,ZipArchive::OPSYS_UNIX,0100600<<16);}if(!$outerZip->close())throw new RuntimeException('Fixture manager archive failed');
$managerCi=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-manager-ci-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$managerCommit,'verified_at'=>$now,'native_run_id'=>7101,'native_job_id'=>7102,'native_conclusion'=>'success','foundation_run_id'=>7103,'foundation_conclusion'=>'success','artifact'=>['id'=>7104,'run_id'=>7101,'name'=>'pos-manager-review-candidate-'.$managerCommit.'-2','bytes'=>filesize($managerArtifact),'sha256'=>digest($managerArtifact),'expires_at'=>$now+3600]],$reviewer);
$md=['format'=>1,'kind'=>'pos-manager-owner-decision','ci_sha256'=>hash('sha256',$managerCi),'source_commit'=>$managerCommit,'release_id'=>$managerManifest['id'],'archive_sha256'=>$managerNative['archive_sha256'],'manifest_sha256'=>$managerNative['manifest_sha256'],'acceptance_sha256'=>digest($managerFolder.'/manager-acceptance.json'),'domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Synthetic independent manager fixture','compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'1.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1],'rollout'=>['mode'=>'pilot','customers'=>[$fixtureBetaCustomer]],'beta_acceptance_sha256'=>null];
$managerDecision=PosPublisherReview::sign($md,$owner);
$mv=PosManagerPublisherReview::authorize($managerCi,$managerDecision,null,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$managerArtifact,$managerFolder,$now);
$managerBetaProof=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-manager-beta-acceptance','release_id'=>$managerManifest['id'],'archive_sha256'=>$managerNative['archive_sha256'],'manifest_sha256'=>$managerNative['manifest_sha256'],'artifact_sha256'=>digest($managerArtifact),'ci_sha256'=>hash('sha256',$managerCi),'accepted_at'=>$now,'result_sha256'=>str_repeat('e',64)],$owner);
$msd=$md;$msd['domain']='stable';$msd['issued_at']=$now;$msd['rollout']=$fixtureStableRollout;$msd['beta_acceptance_sha256']=hash('sha256',$managerBetaProof);
$managerStableDecision=PosPublisherReview::sign($msd,$owner);
$mvStable=PosManagerPublisherReview::authorize($managerCi,$managerStableDecision,$managerBetaProof,pem($reviewer),kid($reviewer),pem($owner),kid($owner),$managerArtifact,$managerFolder,$now);
put($dest.'/manager-ci.json',$managerCi);put($dest.'/manager-decision.json',$managerDecision);put($dest.'/manager-stable-decision.json',$managerStableDecision);put($dest.'/manager-beta-proof.json',$managerBetaProof);copy($managerArtifact,$dest.'/manager-artifact.zip');
foreach(['manifest.json','release.zip','manager-acceptance.json'] as $f)copy($managerFolder.'/'.$f,$dest.'/manager-'.$f);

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
   $mpkg=PosUpdateTrust::sign($mv['package'],$packKey);put($dest.'/manager-package.json',$mpkg);
   $triple=$aggregateMeta;$triple['version']=7;$triple['packages'][]=$runtimeEntry($mpkg);
   put($dest.'/triple-catalog.json',PosUpdateTrust::sign($triple,$catKey));
   $triple['version']=8;array_pop($triple['packages']);put($dest.'/omit-manager-catalog.json',PosUpdateTrust::sign($triple,$catKey));

   foreach([['application',$v,$betaDecision,$pkg],['runtime',$rv,$rDecision,$rpkg]] as [$kind,$review,$originalDecision,$envelope]){
     $proof=PosPublisherReview::sign(['format'=>1,'kind'=>'pos-scope-expansion','package_release_id'=>$review['package']['release_id'],'original_decision_sha256'=>hash('sha256',$originalDecision),'prior_catalog_sha256'=>hash('sha256',$aggregateCatalog),'new_catalog_sha256'=>hash('sha256',$expandedAggregate),'package_envelope_sha256'=>hash('sha256',$envelope),'scope'=>'all','issued_at'=>$now-5,'expires_at'=>$now+1800],$owner);
     put($dest.'/aggregate-expand-'.$kind.'.json',$proof);
   }

 }else{
   if($fixturePrivatePilot){
     foreach(['wide'=>$wideStable,'wrong'=>$wrongStable,'public'=>$publicStable] as $kind=>$alt){
       $altPkg=PosUpdateTrust::sign($alt['package'],$packKey);
       $altCatalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'stable','version'=>1,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+1800,'packages'=>[PosApplicationPackage::catalogEntry($altPkg)]],$catKey);
       put($dest.'/stable-'.$kind.'-package.json',$altPkg);put($dest.'/stable-'.$kind.'-catalog.json',$altCatalog);
     }
   }
   $runtimeStablePkg=PosUpdateTrust::sign($rvStable['package'],$packKey);
   $runtimeStableEntry=array_intersect_key($rvStable['package'],array_flip(['release_id','package_type','sequence','visibility','archive_bytes','archive_sha256']))+['envelope_sha256'=>hash('sha256',$runtimeStablePkg)];
   $stableAggregate=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'stable','version'=>2,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+1800,'packages'=>[PosApplicationPackage::catalogEntry($pkg),$runtimeStableEntry]],$catKey);
   put($dest.'/runtime-stable-package.json',$runtimeStablePkg);put($dest.'/stable-aggregate-catalog.json',$stableAggregate);
   $managerStablePkg=PosUpdateTrust::sign($mvStable['package'],$packKey);put($dest.'/manager-stable-package.json',$managerStablePkg);
   $managerStableEntry=array_intersect_key($mvStable['package'],array_flip(['release_id','package_type','sequence','visibility','archive_bytes','archive_sha256']))+['envelope_sha256'=>hash('sha256',$managerStablePkg)];
   $stableTriple=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'stable','version'=>3,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+1800,'packages'=>[PosApplicationPackage::catalogEntry($pkg),$runtimeStableEntry,$managerStableEntry]],$catKey);
   put($dest.'/stable-triple-catalog.json',$stableTriple);

 }
}
put($dest.'/pins.json',canonical(['review_pin'=>kid($reviewer),'owner_pin'=>kid($owner),'beta_root_pin'=>digest($dest.'/beta-root.json'),'stable_root_pin'=>digest($dest.'/stable-root.json'),'now'=>$now]));
