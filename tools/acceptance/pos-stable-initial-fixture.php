<?php
declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosStableInitialReview.php';
function put(string $path,string $bytes):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);if(file_put_contents($path,$bytes)!==strlen($bytes))throw new RuntimeException('fixture write failed');}
function canonical(array $a):string{return PosUpdateTrust::canonical($a);}
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||$argc!==2)exit(1);
$base=realpath($argv[1]);$temp=realpath(getenv('RUNNER_TEMP')?:'');
if(!$base||!$temp||!str_starts_with($base,$temp.DIRECTORY_SEPARATOR))exit(1);
$src=$base.'/app-src';$out=$base.'/app-out';mkdir($out);$input=$base.'/input';mkdir($input);mkdir($input.'/application');mkdir($input.'/manager');
foreach(['app/Config/Paths.php','app/Database/Migrations/20261224030000_Fixture.php','public/index.php','public/.htaccess','writable/.htaccess','.env.example','vendor/autoload.php','spark','LICENSE','public/resources/js/app.js','public/uploads/.htaccess','writable/uploads/importCustomers.csv'] as $p)put($src.'/'.$p,'fixture:'.$p);
$deps=[['name'=>'fixture/library','version'=>'1.0.0','license'=>['MIT'],'source'=>['reference'=>str_repeat('a',40)]]];
put($src.'/composer.lock',canonical(['packages'=>$deps,'packages-dev'=>[]]));
put($src.'/vendor/composer/installed.json',canonical(['dev'=>false,'packages'=>$deps]));
put($src.'/vendor/composer/installed.php','<?php return ["root"=>["dev"=>false]];');
put($src.'/package-lock.json',json_encode(['lockfileVersion'=>3,'packages'=>['node_modules/test'=>['version'=>'1.0.0','license'=>'MIT']]],JSON_THROW_ON_ERROR));
foreach(['lato','news-cycle','open-sans','raleway','roboto','source-sans-pro','ubuntu'] as $slug){
    put($src.'/public/resources/theme-fonts/'.$slug.'/LICENSE.txt','fixture-license');
    for($n=0;$n<15;$n++)put($src.'/public/resources/theme-fonts/'.$slug.'/fixture-'.$n.'.woff2','fixture-font');
}
foreach(['tajawal','ibm-plex','noto-sans','cairo'] as $slug)put($src.'/public/fonts/pos-print/'.$slug.'-OFL.txt','fixture-license');

$epoch=1760000000;$appCommit=str_repeat('a',40);$managerCommit=str_repeat('b',40);$installerCommit=str_repeat('c',40);
$a=PosApplicationPackage::build($src,'3.4.5',$appCommit,1,$out,$epoch);
$src=$base.'/manager-src';$out=$base.'/manager-out';mkdir($out);
foreach(PosManagerRelease::FILES as $f)put($src.'/'.$f,'fixture:'.$f);
$m=PosManagerRelease::build($src,'3.2.1',$managerCommit,1,$out,$epoch);
foreach(['application'=>[$a['directory'],['build-evidence.json','manifest.json','release.zip','sbom.cdx.json']],'manager'=>[$m['directory'],['manifest.json','release.zip']]] as $role=>[$dir,$files]){
    $z=new ZipArchive();if($z->open($input.'/'.$role.'-artifact.zip',ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('fixture artifact');
    foreach($files as $name){if(!copy($dir.'/'.$name,$input.'/'.$role.'/'.$name)||!$z->addFile($dir.'/'.$name,$name))throw new RuntimeException('fixture artifact file');}
    if(!$z->close())throw new RuntimeException('fixture artifact close');
}
$rt=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
put($input.'/context.json',canonical(['format'=>1,'domain'=>'stable','application_sequence'=>1,'runtime_versions'=>$rt,'schema_version'=>20261224030000]));
put($input.'/runtime-manifest.json',canonical(['format'=>1,'fixture_only'=>true]));
$checks=[];foreach(['application_build','application_acceptance','manager_build','manager_acceptance','installer_security'] as $i=>$name){
    $checks[$name]=['commit'=>str_starts_with($name,'application')?$appCommit:(str_starts_with($name,'manager')?$managerCommit:$installerCommit),'run_ids'=>[$i+1],'conclusion'=>'success'];
}
$e=['format'=>1,'kind'=>'pos-stable-local-initial-ci-review','repository'=>'e-proo/pos','branch'=>'pos/development','reviewed_at'=>time(),'application_commit'=>$appCommit,'manager_commit'=>$managerCommit,'installer_commit'=>$installerCommit,'application_artifact_sha256'=>hash_file('sha256',$input.'/application-artifact.zip'),'manager_artifact_sha256'=>hash_file('sha256',$input.'/manager-artifact.zip'),'checks'=>$checks,'license_review_completed'=>true];
put($input.'/review-evidence.json',canonical($e));
echo json_encode(['evidence_sha256'=>hash_file('sha256',$input.'/review-evidence.json')],JSON_THROW_ON_ERROR),PHP_EOL;
