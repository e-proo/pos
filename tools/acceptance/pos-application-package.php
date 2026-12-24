<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosApplicationPackage.php';

$root=sys_get_temp_dir().'/pos-app-package-'.bin2hex(random_bytes(8));mkdir($root,0700);
register_shutdown_function(static function()use($root):void{
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}
    rmdir($root);
});
$count=0;
function check(bool $ok,string $name):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$count.': '.$name.PHP_EOL;}
function deny(callable $fn,string $name,string $reason=''):void{try{$fn();}catch(Throwable $e){check($reason===''||str_contains($e->getMessage(),$reason),$name.' ('.$e->getMessage().')');return;}check(false,$name);}
function put(string $path,string $bytes):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);if(file_put_contents($path,$bytes)!==strlen($bytes))throw new RuntimeException('fixture write failed');}
function canonical(array $a):string{return PosUpdateTrust::canonical($a);}
function fixtureKey():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('fixture key generation');}
function pem(OpenSSLAsymmetricKey $k):string{return openssl_pkey_get_details($k)['key'];}
function kid(OpenSSLAsymmetricKey $k):string{return PosUpdateTrust::publicKeyId(pem($k));}
function digest(string $p):string{return hash_file('sha256',$p);}
function cli(array $args):array{
    $php=getenv('POS_TEST_PHP')?:PHP_BINARY;$script=dirname(__DIR__).'/deployment/pos-application-package.php';
    $proc=proc_open(array_merge([$php,$script],$args),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('fixture CLI start');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($proc),$out,$err];
}
$now=time();$src=$root.'/source';$out=$root.'/out';$rebuild=$root.'/rebuild';$stage=$root.'/stage';mkdir($out);mkdir($rebuild);mkdir($stage);
foreach(['app/Config/Paths.php','public/index.php','public/.htaccess','writable/.htaccess','.env.example','vendor/autoload.php','spark','LICENSE','public/resources/js/app.js','public/uploads/.htaccess','writable/uploads/importCustomers.csv'] as $p)put($src.'/'.$p,'fixture:'.$p);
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
foreach(['.env','app/.env','runtime/php/php.exe','data/db.sql','public/uploads/customer-photo.png','writable/backup/ledger.sql','node_modules/a.js'] as $p)put($src.'/'.$p,'MUTABLE TEST MARKER');
$sha=str_repeat('a',40);$epoch=1760000000;
$badLock=$deps;$badLock[0]['version']='1.0.1';
put($src.'/vendor/composer/installed.json',canonical(['dev'=>false,'packages'=>$badLock]));
deny(fn()=>PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$out,$epoch),'mismatched lock/installed production package denied','differ');
put($src.'/vendor/composer/installed.json',canonical(['dev'=>false,'packages'=>$deps]));
put($src.'/app/fixture.pem','fake credential');
deny(fn()=>PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$out,$epoch),'forbidden key filename denied','Forbidden');
unlink($src.'/app/fixture.pem');
put($src.'/app/secret-test.php','fake marker');
deny(fn()=>PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$out,$epoch),'forbidden secret filename denied','Forbidden');
unlink($src.'/app/secret-test.php');
put($src.'/app/fixture.php',str_repeat('x',65530).'-----BEGIN '. 'PRIVATE KEY-----');
deny(fn()=>PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$out,$epoch),'private material scanner catches cross-chunk token','Potential');
unlink($src.'/app/fixture.php');
put($src.'/app/fixture.dll','fake runtime');
deny(fn()=>PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$out,$epoch),'runtime binary in app forbidden','Forbidden');
unlink($src.'/app/fixture.dll');
$p=PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$out,$epoch);
check($p['unsigned']&&!file_exists($p['directory'].'/manifest.sig'),'compiler needs no publisher key');
$m=PosRelease::inspectUnsignedApplication($p['directory'].'/release.zip',$p['directory'].'/manifest.json');
check(!array_intersect(['.env','runtime/php/php.exe','public/uploads/customer-photo.png','writable/backup/ledger.sql'],array_keys($m['files'])),'runtime and customer data excluded');
check(is_file($p['directory'].'/sbom.cdx.json')&&is_file($p['directory'].'/build-evidence.json'),'SBOM and build receipt produced');
touch($src.'/public/index.php',$epoch+2000);
$p2=PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$rebuild,$epoch);
foreach(['release.zip','manifest.json','sbom.cdx.json','build-evidence.json'] as $f)check(digest($p['directory'].'/'.$f)===digest($p2['directory'].'/'.$f),'reproducible '.$f.' with changed source mtime');
deny(fn()=>PosApplicationPackage::build($src,'1.0.0-beta.2',$sha,2,$out,$epoch),'existing build never overwritten','already exists');
$rk=fixtureKey();$ck=fixtureKey();$pk=fixtureKey();$keys=[$rk,$ck,$pk];
$rootMeta=['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+1000000,
'keys'=>array_map(static fn($k)=>['id'=>kid($k),'pem'=>pem($k)],$keys),
'roles'=>['root'=>['keyids'=>[kid($rk)],'threshold'=>1],'catalog'=>['keyids'=>[kid($ck)],'threshold'=>1],'package'=>['keyids'=>[kid($pk)],'threshold'=>1]]];
$rootRaw=PosUpdateTrust::sign($rootMeta,$rk);$anchor=hash('sha256',$rootRaw);$trust=$root.'/trust';PosUpdateTrustStore::initialize($trust,$rootRaw,$anchor,'beta',$now);
$rt=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
$context=['domain'=>'beta','platform'=>'windows','architecture'=>'x64','manager_version'=>'1.0.0','runtime_versions'=>$rt,'schema_version'=>70,'sequences'=>['application'=>1,'manager'=>1,'runtime'=>1,'installer'=>1]];
$contextPath=$root.'/context.json';put($contextPath,canonical($context));
function delivery(array $build,int $seq,string $dest,array $rt,int $now,OpenSSLAsymmetricKey $packageKey,OpenSSLAsymmetricKey $catalogKey):array{
    $dir=$build['directory'];mkdir($dest);
    $m=PosRelease::inspectUnsignedApplication($dir.'/release.zip',$dir.'/manifest.json');
    $a=['format'=>1,'source_commit'=>$m['commit'],'archive_sha256'=>$m['archive_sha256'],'file_manifest_sha256'=>digest($dir.'/manifest.json'),
        'build_evidence_sha256'=>digest($dir.'/build-evidence.json'),'sbom_sha256'=>digest($dir.'/sbom.cdx.json'),'domain'=>'beta','root_version'=>1,
        'issued_at'=>$now-5,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Disposable tested fixture',
        'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'1.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,
        'schema_from_min'=>70,'schema_from_max'=>70,'schema_to'=>70,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>$seq-1]];
    $approval=$dest.'-approval.json';put($approval,canonical($a));
    $p=PosApplicationPackage::compose($dir,$approval);
    $signed=PosUpdateTrust::sign($p,$packageKey);
    $cat=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>$seq-1,'root_version'=>1,
        'issued_at'=>$now-5,'expires_at'=>$now+3600,'packages'=>[PosApplicationPackage::catalogEntry($signed)]],$catalogKey);
    put($dest.'/package.json',$signed);put($dest.'/catalog.json',$cat);
    copy($dir.'/release.zip',$dest.'/release.zip');copy($dir.'/manifest.json',$dest.'/manifest.json');
    return [$cat,$signed,$approval];
}
$usb=$root.'/usb';[$cat,$package,$approval]=delivery($p,2,$usb,$rt,$now,$pk,$ck);
check(cli(['inspect',$usb])[0]===0&&!PosApplicationPackage::inspect($usb)['trusted'],'inspect never implies trust');
$badApproval=PosUpdateTrust::decodeCanonical(file_get_contents($approval));$badApproval['archive_sha256']=str_repeat('0',64);
put($root.'/bad-approval.json',canonical($badApproval));
deny(fn()=>PosApplicationPackage::compose($p['directory'],$root.'/bad-approval.json'),'changed approval digest rejected','exact reviewed');
put($usb.'/extra.exe','not executable');
deny(fn()=>PosApplicationPackage::bundle($usb),'unexpected USB file rejected','exactly');unlink($usb.'/extra.exe');
$validArchive=file_get_contents($usb.'/release.zip');put($usb.'/release.zip',str_repeat('x',strlen($validArchive)));
$r=cli(['stage',$trust,$anchor,$contextPath,$usb,$stage]);
check($r[0]!==0&&PosUpdateTrustStore::status($trust,$anchor,$now)['state']['catalog_version']===0,'corrupt USB rejected without advancing high-water');put($usb.'/release.zip',$validArchive);
$r=cli(['verify',$trust,$anchor,$contextPath,$usb]);check($r[0]===0&&glob($stage.'/*')===[],'verified offline package without staging or activation');
$r=cli(['stage',$trust,$anchor,$contextPath,$usb,$stage]);if($r[0]!==0)throw new RuntimeException($r[2]);$s=json_decode($r[1],true,flags:JSON_THROW_ON_ERROR);
$id=$s['candidate']['id'];$candidate=$stage.'/'.$id;
check($s['candidate']['active']===false&&is_file($candidate.'/public/index.php')&&!file_exists($candidate.'/.release-manifest.sig'),'new isolated stage not accepted by legacy activation');
check(cli(['recheck',$trust,$anchor,$contextPath,$usb.'/catalog.json',$usb.'/package.json',$stage])[0]===0,'staged candidate rechecked against current trust');
check(cli(['stage',$trust,$anchor,$contextPath,$usb,$stage])[0]!==0,'stage cannot overwrite candidate');
put($candidate.'/public/extra.php','untrusted');
check(cli(['recheck',$trust,$anchor,$contextPath,$usb.'/catalog.json',$usb.'/package.json',$stage])[0]!==0,'extra candidate file rejected');unlink($candidate.'/public/extra.php');
put($candidate.'/public/index.php','tampered');
check(cli(['recheck',$trust,$anchor,$contextPath,$usb.'/catalog.json',$usb.'/package.json',$stage])[0]!==0,'changed candidate file rejected');
put($candidate.'/public/index.php','fixture:public/index.php');
put($src.'/public/index.php','fixture:version 3');
$p3=PosApplicationPackage::build($src,'1.0.0-beta.3',str_repeat('b',40),3,$out,$epoch+10);
$usb3=$root.'/usb3';[$cat3,$pkg3]=delivery($p3,3,$usb3,$rt,$now,$pk,$ck);
// A correctly signed but malicious ZIP still must fail the structural
// verifier. Create a Unix symlink attribute on an existing entry and rebind
// all signed hashes so the test reaches the archive validator.
$evil=$root.'/evil';mkdir($evil);copy($usb3.'/release.zip',$evil.'/release.zip');
$zip=new ZipArchive();if($zip->open($evil.'/release.zip')!==true||!$zip->setExternalAttributesName('public/index.php',ZipArchive::OPSYS_UNIX,0120777<<16)||!$zip->close())throw new RuntimeException('Malicious ZIP fixture failed.');
$evilManifest=json_decode(file_get_contents($usb3.'/manifest.json'),true,flags:JSON_THROW_ON_ERROR);
$evilManifest['archive_bytes']=filesize($evil.'/release.zip');$evilManifest['archive_sha256']=digest($evil.'/release.zip');
put($evil.'/manifest.json',json_encode($evilManifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n");
$evilPackage=PosUpdateTrust::payload($pkg3);$evilPackage['archive_bytes']=$evilManifest['archive_bytes'];$evilPackage['archive_sha256']=$evilManifest['archive_sha256'];$evilPackage['file_manifest_sha256']=digest($evil.'/manifest.json');
$evilRaw=PosUpdateTrust::sign($evilPackage,$pk);
$evilCatalog=PosUpdateTrust::payload($cat3);$evilCatalog['packages']=[PosApplicationPackage::catalogEntry($evilRaw)];
put($evil.'/catalog.json',PosUpdateTrust::sign($evilCatalog,$ck));put($evil.'/package.json',$evilRaw);
$denied=cli(['stage',$trust,$anchor,$contextPath,$evil,$stage]);
check($denied[0]!==0&&str_contains($denied[2],'non-regular')&&count(glob($stage.'/*'))===1&&PosUpdateTrustStore::status($trust,$anchor,time())['state']['catalog_version']===1,'signed malicious ZIP symlink rejected; no staging or high-water advance');

$r=cli(['stage',$trust,$anchor,$contextPath,$usb3,$stage]);if($r[0]!==0)throw new RuntimeException($r[2]);
check(is_file($candidate.'/public/index.php')&&count(glob($stage.'/*'))===2,'two subsequent signed builds stage against same protected Beta root');
check(cli(['recheck',$trust,$anchor,$contextPath,$usb.'/catalog.json',$usb.'/package.json',$stage])[0]!==0,'older staged release cannot bypass newer catalog');
check(file_get_contents($contextPath)===canonical($context)&&!file_exists($root.'/active.json'),'installed version remains untouched until future apply');
echo 'Application package acceptance: '.$count.' checks passed.'.PHP_EOL;
