<?php

declare(strict_types=1);
require __DIR__.'/pos-manager-base-review.php';
require dirname(__DIR__).'/deployment/PosManagerCandidateLab.php';
$start=$n;$lab=$r.'/candidate-lab';mkdir($lab);
$prepared=PosManagerCandidateLab::prepare($d1,$root,$anchor,'beta',$ciRaw,$decisionRaw,fPem($reviewer),kid($reviewer),fPem($owner),kid($owner),$candidate,'2.0.0',2,$src,$lab,$epoch,$rt,$schema,$now);
check(!$prepared['commercial']&&!$prepared['native_candidate_accepted']&&$prepared['native_run_required'],'lab build explicitly not native or commercial acceptance');
check(hash_file('sha256',$lab.'/base-delivery/release.zip')===hash_file('sha256',$d1.'/release.zip')&&hash_file('sha256',$lab.'/base-delivery/manifest.json')===hash_file('sha256',$d1.'/manifest.json'),'approved prior archive and manifest copied byte for byte');
check($prepared['lab_root_sha256']!==$anchor&&hash_file('sha256',$lab.'/lab-root.json')===$prepared['lab_root_sha256'],'ephemeral lab trust distinct from approved prior trust');
$labRoot=file_get_contents($lab.'/lab-root.json');
$labState=PosUpdateTrust::bootstrap($labRoot,$prepared['lab_root_sha256'],'beta',$now);
$baseBundle=PosApplicationPackage::bundle($lab.'/base-delivery');$targetBundle=PosApplicationPackage::bundle($lab.'/candidate-delivery');
$baseCatalog=PosUpdateTrust::acceptCatalog($labRoot,$baseBundle['catalog'],$labState,$now);
$context=['domain'=>'beta','platform'=>'windows','architecture'=>'x64','manager_version'=>'0.0.0','runtime_versions'=>$rt,'schema_version'=>$schema,'sequences'=>['application'=>1,'manager'=>0,'runtime'=>1,'installer'=>1]];
$verified=PosUpdateTrust::authorizePackage($labRoot,$baseBundle['catalog'],$baseBundle['package'],$baseCatalog['state'],$context,'manager',$now);
check($verified['package']['sequence']===1&&$verified['package']['archive_sha256']===$prepared['base_archive_sha256'],'lab bootstrap signs only exact previous manager archive');
$cat=PosUpdateTrust::acceptCatalog($labRoot,$targetBundle['catalog'],$verified['state'],$now);
deny(fn()=>PosUpdateTrust::authorizePackage($labRoot,$targetBundle['catalog'],$targetBundle['package'],$cat['state'],$context,'manager',$now),'target manager cannot skip actual baseline');
$context['manager_version']='1.0.0';$context['sequences']['manager']=1;
$v=PosUpdateTrust::authorizePackage($labRoot,$targetBundle['catalog'],$targetBundle['package'],$cat['state'],$context,'manager',$now);
check($v['package']['sequence']===2&&$v['package']['archive_sha256']===$prepared['target_archive_sha256'],'candidate envelope binds exact new archive and preceding version and sequence');
deny(fn()=>PosUpdateTrust::bootstrap($labRoot,$anchor,'beta',$now),'disposable trust cannot replace production root');
deny(fn()=>PosManagerCandidateLab::prepare($d1,$root,$anchor,'beta',$ciRaw,$decisionRaw,fPem($reviewer),kid($reviewer),fPem($owner),kid($owner),$candidate,'2.0.0',2,$src,$lab,$epoch,$rt,$schema,$now),'lab preparation cannot overwrite existing evidence');
$files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lab,FilesystemIterator::SKIP_DOTS));
foreach($files as $file){if(str_ends_with($file->getFilename(),'.json'))check(!str_contains(file_get_contents($file->getPathname()),'PRIVATE KEY'),'no persisted private key: '.$file->getFilename());}
// A real deployed prior manager might be sequence 2 or higher. The isolated
// bootstrap is not a commercial downgrade: it follows the approved archive
// under disposable trust, then the target has exactly preceding sequence.
$base2=PosManagerRelease::inspect($d2.'/release.zip',$d2.'/manifest.json');
$p2Raw=file_get_contents($d2.'/package.json');$p2=PosUpdateTrust::payload($p2Raw);$c2Raw=file_get_contents($d2.'/catalog.json');
$nextCommit=str_repeat('e',40);
$ci2=array_replace($ci,['source_commit'=>$base2['commit'],'version'=>$base2['version'],'sequence'=>2,'release_id'=>$base2['id'],'manifest_sha256'=>$p2['file_manifest_sha256'],'archive_sha256'=>$p2['archive_sha256'],'envelope_sha256'=>hash('sha256',$p2Raw),'catalog_sha256'=>hash('sha256',$c2Raw),'approval_sha256'=>$p2['approval_sha256']]);
$ci2Raw=PosPublisherReview::sign($ci2,$reviewer);
$owner2=PosPublisherReview::sign(array_replace($decision,['ci_sha256'=>hash('sha256',$ci2Raw),'candidate_commit'=>$nextCommit,'candidate_version'=>'3.0.0','candidate_sequence'=>3]),$owner);
$lab2=$r.'/candidate-lab-seq2';mkdir($lab2);put($src.'/windows/Get-PosWindowsStatus.ps1','fixture distinct source for actual candidate 3');
$prep2=PosManagerCandidateLab::prepare($d2,$root,$anchor,'beta',$ci2Raw,$owner2,fPem($reviewer),kid($reviewer),fPem($owner),kid($owner),$nextCommit,'3.0.0',3,$src,$lab2,$epoch,$rt,$schema,$now);
$inst2=$r.'/lab-installed-seq2';mkdir($inst2);
put($inst2.'/control/installed.json',json_encode(['state'=>'ready_local_only','sequence'=>1,'release'=>'3.4.5-lab-'.str_repeat('c',40),'database'=>'pos_fixture']));
put($inst2.'/data/marker','untouched');
$first=PosManagerControl::bootstrap($inst2,file_get_contents($lab2.'/lab-root.json'),$prep2['lab_root_sha256'],'beta',$rt,$schema,$lab2.'/base-delivery',$now);
health($inst2,$first);$actual=PosManagerControl::commit($inst2,$first['transaction'],$schema,$now);
check($actual['manager']['sequence']===2&&$actual['manager']['version']==='2.0.0','disposable protected bootstrap installs exact already approved prior manager sequence 2');
$next=PosManagerControl::prepare($inst2,$lab2.'/candidate-delivery',$schema,$now);health($inst2,$next);$actual=PosManagerControl::commit($inst2,$next['transaction'],$schema,$now);
check($actual['manager']['sequence']===3&&$actual['manager']['version']==='3.0.0'&&file_get_contents($inst2.'/data/marker')==='untouched','protected control advances from actual preceding sequence 2 to 3 in isolated fixture');
deny(fn()=>PosManagerControl::prepare($inst2,$lab2.'/candidate-delivery',$schema,$now),'candidate replay refused after protected commit');
// Exercise actual signed candidate + dependency application aggregate bytes.
$appSource=$r.'/dependency-app-source';
foreach(['app/Config/Paths.php','public/index.php','public/.htaccess','writable/.htaccess','.env.example','vendor/autoload.php','spark','LICENSE','public/resources/js/app.js','public/uploads/.htaccess','writable/uploads/importCustomers.csv'] as $path)put($appSource.'/'.$path,'fixture:'.$path);
$deps=[['name'=>'fixture/library','version'=>'1.0.0','license'=>['MIT'],'source'=>['reference'=>str_repeat('a',40)]]];
put($appSource.'/composer.lock',can(['packages'=>$deps,'packages-dev'=>[]]));
put($appSource.'/vendor/composer/installed.json',can(['dev'=>false,'packages'=>$deps]));
put($appSource.'/vendor/composer/installed.php','<?php return ["root"=>["dev"=>false]];');
put($appSource.'/package-lock.json',json_encode(['lockfileVersion'=>3,'packages'=>['node_modules/test'=>['version'=>'1.0.0','license'=>'MIT']]],JSON_THROW_ON_ERROR));
foreach(['lato','news-cycle','open-sans','raleway','roboto','source-sans-pro','ubuntu'] as $slug){
    put($appSource.'/public/resources/theme-fonts/'.$slug.'/LICENSE.txt','fixture-license');
    for($index=0;$index<15;$index++)put($appSource.'/public/resources/theme-fonts/'.$slug.'/fixture-'.$index.'.woff2','fixture-font');
}
foreach(['tajawal','ibm-plex','noto-sans','cairo'] as $slug)put($appSource.'/public/fonts/pos-print/'.$slug.'-OFL.txt','fixture-license');
$appLab=$r.'/candidate-with-dependency';mkdir($appLab);
$appProof=PosManagerCandidateLab::prepare($d2,$root,$anchor,'beta',$ci2Raw,$owner2,fPem($reviewer),kid($reviewer),fPem($owner),kid($owner),$nextCommit,'3.0.0',3,$src,$appLab,$epoch,$rt,$schema,$now,$appSource);
$bundleDir=$appLab.'/app-dependency-delivery';$applicationBundle=PosApplicationPackage::bundle($bundleDir);$managerBundle=PosApplicationPackage::bundle($appLab.'/candidate-delivery');
check($applicationBundle['catalog']===$managerBundle['catalog'],'application and manager share exact immutable aggregate catalog');
check($appProof['dependency_app_required_manager']==='3.0.0'&&$appProof['dependency_app_archive_sha256']===hash_file('sha256',$bundleDir.'/release.zip')&&$appProof['dependency_app_manifest_sha256']===hash_file('sha256',$bundleDir.'/manifest.json'),'dependency proof binds actual signed application bytes and required manager');
$labRoot=file_get_contents($appLab.'/lab-root.json');$trust=PosUpdateTrust::bootstrap($labRoot,$appProof['lab_root_sha256'],'beta',$now);
$cat=PosUpdateTrust::acceptCatalog($labRoot,$applicationBundle['catalog'],$trust,$now);
$oldContext=['domain'=>'beta','platform'=>'windows','architecture'=>'x64','manager_version'=>'2.0.0','runtime_versions'=>$rt,'schema_version'=>$schema,'sequences'=>['application'=>1,'manager'=>2,'runtime'=>1,'installer'=>1]];
deny(fn()=>PosUpdateTrust::authorizePackage($labRoot,$applicationBundle['catalog'],$applicationBundle['package'],$cat['state'],$oldContext,'application',$now),'probe is denied before exact new manager');
$oldContext['manager_version']='3.0.0';$oldContext['sequences']['manager']=3;
$approvedProbe=PosUpdateTrust::authorizePackage($labRoot,$applicationBundle['catalog'],$applicationBundle['package'],$cat['state'],$oldContext,'application',$now);
check($approvedProbe['package']['archive_sha256']===$appProof['dependency_app_archive_sha256']&&$approvedProbe['package']['sequence']===2,'same catalog allows only exact probe after target manager');
echo 'Manager candidate lab input: '.($n-$start).' additional checks passed.'.PHP_EOL;
