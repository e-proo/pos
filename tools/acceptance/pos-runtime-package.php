<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosRuntimePlan.php';

$r=sys_get_temp_dir().'/pos-runtime-'.bin2hex(random_bytes(8));mkdir($r);
register_shutdown_function(static function()use($r):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $e){if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($r);});
$n=0;
function check(bool $ok,string $name):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$n.': '.$name.PHP_EOL;}
function deny(callable $f,string $name):void{try{$f();}catch(Throwable){check(true,$name);return;}check(false,$name);}
function put(string $path,string $v):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$v);}
function keyPair():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('fixture key');}
function pem(OpenSSLAsymmetricKey $k):string{return openssl_pkey_get_details($k)['key'];}
function kid(OpenSSLAsymmetricKey $k):string{return PosUpdateTrust::publicKeyId(pem($k));}
function can(array $a):string{return PosUpdateTrust::canonical($a);}
$source=$r.'/vendor';$out=$r.'/out';$out2=$r.'/out2';$stage=$r.'/stage';$trust=$r.'/trust';
foreach([$source,$out,$out2,$stage] as $dir)mkdir($dir);
$required=['apache/bin/httpd.exe','apache/conf/mime.types','apache/modules/mod_ssl.so','apache/LICENSE','php/php.exe','php/php8ts.dll','php/php8apache2_4.dll','php/ext/php_mysqli.dll','php/ext/php_intl.dll','php/ext/php_openssl.dll','php/ext/php_mbstring.dll','php/ext/php_zip.dll','php/license.txt','mariadb/bin/mariadbd.exe','mariadb/bin/mariadb.exe','mariadb/bin/mariadb-admin.exe','mariadb/bin/mariadb-install-db.exe','mariadb/bin/mariadb-dump.exe','mariadb/bin/mariadb-upgrade.exe','mariadb/COPYING','prerequisites/vc-redist.json','prerequisites/vc_redist.x64.exe'];
foreach($required as $path)put($source.'/'.$path,'synthetic-fixture-only '.$path);
function inventory(string $src,array $paths):string{
    $entries=[];foreach($paths as $p)$entries[]=['path'=>$p,'sha256'=>hash_file('sha256',$src.'/'.$p),'bytes'=>filesize($src.'/'.$p)];
    $raw=json_encode(['format'=>1,'files'=>$entries],JSON_THROW_ON_ERROR);
    put($src.'/runtime-manifest.json',$raw);return hash('sha256',$raw);
}
$pin=inventory($source,$required);
$review=['php'=>['from'=>'8.4.28','to'=>'8.4.29','vendor_source'=>'https://downloads.php.net/~windows/releases/archives/php-8.4.29-Win32-vs17-x64.zip','vendor_sha256'=>str_repeat('a',64),'license'=>'https://www.php.net/license/']];
$apache=['apache'=>['from'=>'2.4.71','to'=>'2.4.72','vendor_source'=>'https://www.apachelounge.com/download/a.zip','vendor_sha256'=>str_repeat('b',64),'license'=>'https://www.apache.org/licenses/']];
$maria=['mariadb'=>['from'=>'11.8.8','to'=>'11.8.9','vendor_source'=>'https://archive.mariadb.org/mariadb-11.8.9/winx64-packages/a.zip','vendor_sha256'=>str_repeat('c',64),'license'=>'https://mariadb.com/kb/en/mariadb-license/']];
$vc=['vc'=>['from'=>'14.51.0.0','to'=>'14.52.37025.0','vendor_source'=>'https://aka.ms/vc14/vc_redist.x64.exe','vendor_sha256'=>hash_file('sha256',$source.'/prerequisites/vc_redist.x64.exe'),'license'=>'https://learn.microsoft.com/cpp/windows/redistributing-visual-cpp-files']];
$commit=str_repeat('e',40);$epoch=1760000000;
function build(array $review,string $pin,string $output,string $version='2.0.0',int $seq=2):array{
    global $source,$commit,$epoch;return PosRuntimePackage::build($source,$pin,$review,$version,$commit,$seq,$output,$epoch);
}
$b=build($review,$pin,$out);$b2=build($review,$pin,$out2);
check($b['unsigned']&&$b['archive_sha256']===$b2['archive_sha256']&&$b['manifest_sha256']===$b2['manifest_sha256'],'deterministic independently pinned unsigned component build');
$archive=$b['directory'].'/release.zip';$manifest=$b['directory'].'/manifest.json';$raw=file_get_contents($manifest);$m=PosRuntimePackage::inspect($archive,$manifest);
check(array_keys($m['components'])===['php']&&count($m['files'])===9&&str_starts_with($m['files'][0]['path'],'php/'),'only selected PHP files, no installer, app, other runtime or database');
deny(fn()=>build($review,$pin,$out),'immutable package output');
deny(fn()=>build($review,str_repeat('0',64),$out,'2.0.1'),'wrong vendor-tree pin rejected');
$bad=$review;$bad['php']['to']='8.4.28';deny(fn()=>build($bad,$pin,$out,'2.0.1'),'no version change denied');
$bad['php']['to']='8.3.99';deny(fn()=>build($bad,$pin,$out,'2.0.1'),'unapproved PHP family/downgrade denied');
$bad=$review;$bad['php']['vendor_source']='https://attacker.invalid/fake.zip';deny(fn()=>build($bad,$pin,$out,'2.0.1'),'vendor reference outside reviewed hosts denied');
deny(fn()=>build($review+$maria,$pin,$out,'2.0.1'),'MariaDB isolated from web runtime updates');
deny(fn()=>build($review+$vc,$pin,$out,'2.0.1'),'shared VC update separate from private runtimes');
$pair=build($review+$apache,$pin,$out,'2.0.1',3);
check(count($pair['components'])===2,'Apache/PHP compatibility pair allowed');
check(count(build($maria,$pin,$out,'2.0.2',4)['components'])===1,'independent MariaDB package');
check(count(build($vc,$pin,$out,'2.0.3',5)['components'])===1,'independent VC prerequisite package');
$badVc=$vc;$badVc['vc']['vendor_sha256']=str_repeat('0',64);deny(fn()=>build($badVc,$pin,$out,'2.0.4'),'VC binary must equal reviewed publisher pin');
put($source.'/php/unlisted.dll','unexpected');
deny(fn()=>build($review,$pin,$out,'2.0.4'),'unlisted vendor file denied');unlink($source.'/php/unlisted.dll');
put($source.'/php/php.exe','tampered');
deny(fn()=>build($review,$pin,$out,'2.0.4'),'changed vendor bytes denied');put($source.'/php/php.exe','synthetic-fixture-only php/php.exe');
put($source.'/php/ext/Hidden.dll','case1');put($source.'/php/ext/hidden.dll','case2');
$casePin=inventory($source,array_merge($required,['php/ext/Hidden.dll','php/ext/hidden.dll']));
deny(fn()=>build($review,$casePin,$out,'2.0.4'),'case-colliding file names denied');@unlink($source.'/php/ext/Hidden.dll');@unlink($source.'/php/ext/hidden.dll');
$pin=inventory($source,$required);
$now=time();$schema=20261224030000;
$rt=['apache'=>'2.4.71','php'=>'8.4.28','mariadb'=>'11.8.8','vc'=>'14.51.0.0'];
$installed=['domain'=>'beta','platform'=>'windows','architecture'=>'x64','manager_version'=>'2.0.0','runtime_versions'=>$rt,'schema_version'=>$schema,'sequences'=>['application'=>1,'manager'=>2,'runtime'=>1,'installer'=>1]];
$rk=keyPair();$ck=keyPair();$pk=keyPair();
$root=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,'keys'=>array_map(static fn($k)=>['id'=>kid($k),'pem'=>pem($k)],[$rk,$ck,$pk]),'roles'=>['root'=>['keyids'=>[kid($rk)],'threshold'=>1],'catalog'=>['keyids'=>[kid($ck)],'threshold'=>1],'package'=>['keyids'=>[kid($pk)],'threshold'=>1]]],$rk);
$anchor=hash('sha256',$root);PosUpdateTrustStore::initialize($trust,$root,$anchor,'beta',$now);
function signed(array $m,string $manifestRaw,int $catalogVersion=1,string $type='runtime'):array{
    global $now,$rt,$schema,$pk,$ck;
    $p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,'release_id'=>$m['id'],'version'=>$m['version'],'source_commit'=>$m['commit'],'sequence'=>$m['sequence'],'package_type'=>$type,'visibility'=>'private','approval_sha256'=>str_repeat('f',64),'notes'=>'Runtime fixture only','archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>hash('sha256',$manifestRaw),'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'2.0.0','manager_max'=>'2.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>$m['sequence']-1]];
    $pkg=PosUpdateTrust::sign($p,$pk);
    $cat=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>$catalogVersion,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+3600,'packages'=>[['release_id'=>$p['release_id'],'package_type'=>$type,'sequence'=>$p['sequence'],'visibility'=>'private','envelope_sha256'=>hash('sha256',$pkg),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']]]],$ck);
    return [$cat,$pkg];
}
[$cat,$pkg]=signed($m,$raw);
[$wrongCat,$wrongPkg]=signed($m,$raw,1,'manager');deny(fn()=>PosUpdateTrustStore::prepareRuntime($trust,$anchor,$wrongCat,$wrongPkg,$installed,$archive,$manifest,$stage,$now),'runtime operation refuses manager role');
$priorPreviewState=PosUpdateTrustStore::status($trust,$anchor,$now)['state'];
$offlinePreview=PosUpdateTrustStore::previewRuntime($trust,$anchor,$cat,$pkg,$installed,$raw,$now);
check($offlinePreview['components']['php']['to']==='8.4.29'&&PosUpdateTrust::canonical(PosUpdateTrustStore::status($trust,$anchor,$now)['state'])===PosUpdateTrust::canonical($priorPreviewState),'fresh offline runtime catalog can be previewed without advancing catalog/package high-water');
PosUpdateTrustStore::acceptCatalog($trust,$anchor,$cat,$now);
$preview=PosUpdateTrustStore::previewRuntime($trust,$anchor,$cat,$pkg,$installed,$raw,$now);
check(!$preview['active']&&!$preview['payload_verified']&&$preview['components']['php']['to']==='8.4.29'&&$preview['expanded_bytes']===array_sum(array_column($m['files'],'bytes'))&&!isset(PosUpdateTrustStore::status($trust,$anchor,$now)['state']['observed']['runtime']),'signed metadata preview does not advance runtime observation');
$wrong=$installed;$wrong['runtime_versions']['php']='8.4.27';deny(fn()=>PosUpdateTrustStore::prepareRuntime($trust,$anchor,$cat,$pkg,$wrong,$archive,$manifest,$stage,$now),'incompatible measured runtime denied');
$corrupt=$r.'/corrupt.zip';copy($archive,$corrupt);file_put_contents($corrupt,'x',FILE_APPEND);
deny(fn()=>PosUpdateTrustStore::prepareRuntime($trust,$anchor,$cat,$pkg,$installed,$corrupt,$manifest,$stage,$now),'corrupt archive denied');
check(!isset(PosUpdateTrustStore::status($trust,$anchor,$now)['state']['observed']['runtime']),'failed payload leaves observation unchanged');
deny(fn()=>PosUpdateTrustStore::prepareRuntime($trust,$anchor,$cat,$pkg,$installed,$archive,$manifest,$trust,$now),'trust and stage cannot overlap');
$p=PosUpdateTrustStore::prepareRuntime($trust,$anchor,$cat,$pkg,$installed,$archive,$manifest,$stage,$now);
check(!$p['active']&&$p['candidate']['components']['php']['to']==='8.4.29'&&is_file($p['candidate']['path'].'/php/php.exe'),'verified runtime staged, not activated');
check(PosUpdateTrustStore::status($trust,$anchor,$now)['state']['observed']['runtime']['sequence']===2,'only full verified payload advances runtime observation');
$again=PosUpdateTrustStore::recheckRuntime($trust,$anchor,$cat,$pkg,$installed,$stage,$now);
check($again['candidate']['manifest_sha256']===$p['candidate']['manifest_sha256'],'reauthorize exact candidate');
$exe=$p['candidate']['path'].'/php/php.exe';$old=file_get_contents($exe);put($exe,'tampered');
deny(fn()=>PosUpdateTrustStore::recheckRuntime($trust,$anchor,$cat,$pkg,$installed,$stage,$now),'tampered candidate refused');put($exe,$old);
put($p['candidate']['path'].'/php/extra.dll','extra');deny(fn()=>PosUpdateTrustStore::recheckRuntime($trust,$anchor,$cat,$pkg,$installed,$stage,$now),'unexpected staged file denied');unlink($p['candidate']['path'].'/php/extra.dll');
$replayed=$installed;$replayed['sequences']['runtime']=2;
deny(fn()=>PosUpdateTrustStore::recheckRuntime($trust,$anchor,$cat,$pkg,$replayed,$stage,$now),'committed sequence replay denied');
$altered=$m;$altered['components']['php']['from']='8.4.27';$altRaw=can($altered);[$altCat,$altPkg]=signed($altered,$altRaw,2);$altFile=$r.'/alternate.json';put($altFile,$altRaw);
deny(fn()=>PosUpdateTrustStore::prepareRuntime($trust,$anchor,$altCat,$altPkg,$installed,$archive,$altFile,$stage,$now),'redefined observed sequence rejected');
$attack=$m;$attack['files'][0]['path']='php/../config/private.ini';$attackRaw=can($attack);$attackFile=$r.'/unsafe.json';put($attackFile,$attackRaw);
deny(fn()=>PosRuntimePackage::inspect($archive,$attackFile),'traversal manifest denied');
$attack=$m;$attack['files'][0]['path']='php/CON.dll';put($attackFile,can($attack));deny(fn()=>PosRuntimePackage::inspect($archive,$attackFile),'Windows device filename denied');
$attack=$m;$attack['files'][0]['path']='php/data/customer.sql';put($attackFile,can($attack));deny(fn()=>PosRuntimePackage::inspect($archive,$attackFile),'business data paths denied');
$zip=$r.'/evil.zip';copy($archive,$zip);$z=new ZipArchive();$z->open($zip);$z->addFromString('php/../evil.exe','x');$z->close();$attack=$m;$attack['archive_bytes']=filesize($zip);$attack['archive_sha256']=hash_file('sha256',$zip);put($attackFile,can($attack));deny(fn()=>PosRuntimePackage::inspect($zip,$attackFile),'extra ZIP traversal entry denied despite matching archive hash');
$zip=$r.'/symlink.zip';copy($archive,$zip);$z=new ZipArchive();$z->open($zip);$z->setExternalAttributesName('php/php.exe',ZipArchive::OPSYS_UNIX,0120777<<16);$z->close();$attack=$m;$attack['archive_bytes']=filesize($zip);$attack['archive_sha256']=hash_file('sha256',$zip);put($attackFile,can($attack));deny(fn()=>PosRuntimePackage::inspect($zip,$attackFile),'ZIP symlink attributes refused');
// Protected native-context adapter: no arbitrary staging path and no
// version supplied by the downloaded manifest may stand in for measured state.
$install=$r.'/installed';mkdir($install);mkdir($install.'/control');
mkdir($install.'/control/update-candidates');mkdir($install.'/control/runtime-candidates');
mkdir($install.'/releases');$release='3.4.5-lab-'.str_repeat('f',40);mkdir($install.'/releases/'.$release);
rename($trust,$install.'/control/update-trust');
put($install.'/control/update-trust.json',can(['format'=>1,'domain'=>'beta','anchor_sha256'=>$anchor,'manager_version'=>'2.0.0','runtime_versions'=>$rt,'initial_schema_version'=>$schema,'manager_sequence'=>2,'runtime_sequence'=>1,'installer_sequence'=>1]));
put($install.'/control/installed.json',json_encode(['state'=>'ready_local_only','sequence'=>1,'release'=>$release,'database'=>'pos_fixture'],JSON_THROW_ON_ERROR));
put($install.'/data/marker','business unchanged');put($install.'/runtime/marker','runtime unchanged');
$delivery=$r.'/delivery';mkdir($delivery);copy($archive,$delivery.'/release.zip');copy($manifest,$delivery.'/manifest.json');put($delivery.'/catalog.json',$cat);put($delivery.'/package.json',$pkg);
$badMeasured=$rt;$badMeasured['php']='8.4.27';
deny(fn()=>PosRuntimePlan::prepare($install,$delivery,$schema,$badMeasured,$now),'protected context refuses measured runtime drift');
$prepared=PosRuntimePlan::prepare($install,$delivery,$schema,$rt,$now);
check($prepared['state']==='verified_runtime_candidate'&&!$prepared['active']&&is_file($prepared['candidate']['path'].'/php/php.exe'),'protected local context stages candidate without activation');
$checked=PosRuntimePlan::recheck($install,$delivery.'/catalog.json',$delivery.'/package.json',$schema,$rt,$now);
check($checked['candidate']['id']===$prepared['candidate']['id'],'protected native context recheck');
check(file_get_contents($install.'/data/marker')==='business unchanged'&&file_get_contents($install.'/runtime/marker')==='runtime unchanged','runtime staging leaves actual data/runtime unchanged');
echo 'Runtime package acceptance: '.$n.' checks passed.'.PHP_EOL;
