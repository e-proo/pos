<?php

declare(strict_types=1);
// Synthetic CI bytes and ephemeral keys only. Never sign or distribute a real release.
require dirname(__DIR__).'/deployment/PosFreshInstallerReview.php';
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||$argc!==2||!is_dir($argv[1]))exit(1);
$r=realpath($argv[1]);
function put(string $path,string $bytes):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$bytes);}
function keypair():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('fixture key');}
function pem(OpenSSLAsymmetricKey $key):string{return openssl_pkey_get_details($key)['key'];}
function kid(OpenSSLAsymmetricKey $key):string{return PosUpdateTrust::publicKeyId(pem($key));}
$src=$r.'/app-source';$out=$r.'/app-built';$dist=$r.'/distribution';$mgrSrc=$r.'/manager-source';$mgrOut=$r.'/manager-built';$delivery=$r.'/manager-delivery';
foreach([$out,$dist,$mgrOut,$delivery] as $dir)mkdir($dir);
$now=time();$schema=20261224030000;$rt=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
foreach(['app/Config/Paths.php','app/Database/Migrations/20261224030000_Fixture.php','public/index.php','public/resources/js/app.js','public/.htaccess','writable/.htaccess','.env.example','vendor/autoload.php','spark','composer.lock','LICENSE','public/uploads/.htaccess','writable/uploads/importCustomers.csv'] as $p)put($src.'/'.$p,'synthetic fixture:'.$p);
put($src.'/vendor/composer/installed.php','<?php return ["root"=>["dev"=>false]];');
$key=keypair();openssl_pkey_export($key,$private);put($r.'/test-private.pem',$private);put($dist.'/publisher-public.pem',pem($key));
$app=PosRelease::build($src,'1.0.0',str_repeat('a',40),1,$out,$r.'/test-private.pem');
mkdir($dist.'/application');foreach(['release.zip'=>'archive','manifest.json'=>'manifest','manifest.sig'=>'signature'] as $name=>$field)copy($app[$field],$dist.'/application/'.$name);
put($dist.'/runtime/runtime-manifest.json','{"format":1,"synthetic":true}');
put($dist.'/runtime/apache/bin/httpd.exe','synthetic bytes only, never execute');
put($dist.'/deployment/existing.php','synthetic placeholder');
foreach(['Install-POS-GUI.cmd','Install-POS.ps1','README-ar.md'] as $name)put($dist.'/'.$name,'synthetic placeholder');
foreach(['Install-POS-GUI.ps1','PosInstallerWizard.psm1'] as $name)copy(dirname(__DIR__).'/deployment/windows/distribution/'.$name,$dist.'/'.$name);
$runtimePin=hash_file('sha256',$dist.'/runtime/runtime-manifest.json');$publisherPin=hash_file('sha256',$dist.'/publisher-public.pem');
put($dist.'/delivery.json',json_encode(['format'=>1,'lab_only'=>false,'release'=>$app['id'],'sequence'=>1,'runtime_manifest_sha256'=>$runtimePin,'publisher_key_sha256'=>$publisherPin],JSON_THROW_ON_ERROR));
foreach(PosManagerRelease::FILES as $f)put($mgrSrc.'/'.$f,'synthetic:'.$f);
$build=PosManagerRelease::build($mgrSrc,'1.0.0',str_repeat('b',40),1,$mgrOut,1760000000);
$m=PosManagerRelease::inspect($build['directory'].'/release.zip',$build['directory'].'/manifest.json');
$rk=keypair();$rk2=keypair();$ck=keypair();$pk=keypair();
$rootMeta=['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'stable','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,
    'keys'=>array_map(static fn($k)=>['id'=>kid($k),'pem'=>pem($k)],[$rk,$rk2,$ck,$pk]),'roles'=>['root'=>['keyids'=>[kid($rk),kid($rk2)],'threshold'=>2],'catalog'=>['keyids'=>[kid($ck)],'threshold'=>1],'package'=>['keyids'=>[kid($pk)],'threshold'=>1]]];
$root=PosUpdateTrust::sign($rootMeta,$rk2,PosUpdateTrust::sign($rootMeta,$rk));
$context=PosUpdateTrust::canonical(['format'=>1,'domain'=>'stable','application_sequence'=>1,'runtime_versions'=>$rt,'schema_version'=>$schema]);put($r.'/root.json',$root);put($r.'/context.json',$context);
$p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'stable','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,
    'release_id'=>$m['id'],'version'=>$m['version'],'source_commit'=>$m['commit'],'sequence'=>1,'package_type'=>'manager','visibility'=>'private','approval_sha256'=>str_repeat('c',64),'notes'=>'Synthetic payload assembly fixture',
    'archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>hash_file('sha256',$build['directory'].'/manifest.json'),
    'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'0.0.0','manager_max'=>'0.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>0,'from_sequence_max'=>0]];
$package=PosUpdateTrust::sign($p,$pk);
$catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'stable','version'=>1,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+3600,
    'packages'=>[['release_id'=>$p['release_id'],'package_type'=>'manager','sequence'=>1,'visibility'=>'private','envelope_sha256'=>hash('sha256',$package),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']]]],$ck);
put($delivery.'/catalog.json',$catalog);put($delivery.'/package.json',$package);
foreach(['manifest.json','release.zip'] as $f)copy($build['directory'].'/'.$f,$delivery.'/'.$f);
echo json_encode(['release'=>$app['id'],'runtime_pin'=>$runtimePin,'publisher_pin'=>$publisherPin,'root_pin'=>hash('sha256',$root),'context_pin'=>hash('sha256',$context),'expected_schema'=>$schema,'manager_release'=>$m['id']],JSON_THROW_ON_ERROR),PHP_EOL;
