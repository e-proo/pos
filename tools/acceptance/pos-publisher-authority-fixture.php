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
 }
}
put($dest.'/pins.json',canonical(['review_pin'=>kid($reviewer),'owner_pin'=>kid($owner),'beta_root_pin'=>digest($dest.'/beta-root.json'),'stable_root_pin'=>digest($dest.'/stable-root.json'),'now'=>$now]));
