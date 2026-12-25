<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosManagerControl.php';

$r=sys_get_temp_dir().'/pos-manager-'.bin2hex(random_bytes(8));mkdir($r);
register_shutdown_function(static function()use($r):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $e){if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($r);});
$n=0;
function check(bool $ok,string $name):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$n.': '.$name.PHP_EOL;}
function deny(callable $f,string $name):void{try{$f();}catch(Throwable){check(true,$name);return;}check(false,$name);}
function put(string $path,string $v):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$v);}
function fkey():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('fixture key');}
function fPem(OpenSSLAsymmetricKey $k):string{return openssl_pkey_get_details($k)['key'];}
function kid(OpenSSLAsymmetricKey $k):string{return PosUpdateTrust::publicKeyId(fPem($k));}
function can(array $a):string{return PosUpdateTrust::canonical($a);}
$src=$r.'/source';$out=$r.'/out';$install=$r.'/installed';mkdir($out);mkdir($install);
foreach(PosManagerRelease::FILES as $f)put($src.'/'.$f,'fixture:'.$f);
put($src.'/windows/Install-PosWindows.ps1','must not be included');
put($src.'/private.pem','never distributed');put($src.'/runtime/secret.exe','never distributed');
$seq=1;$now=time();$schema=20261224030000;$commit=str_repeat('a',40);$epoch=1760000000;
$one=PosManagerRelease::build($src,'1.0.0',$commit,1,$out,$epoch);
check($one['files']===count(PosManagerRelease::FILES)&&$one['unsigned'],'exact allowlist compiler needs no key');
$m=PosManagerRelease::inspect($one['directory'].'/release.zip',$one['directory'].'/manifest.json');
check(!isset($m['files']['private.pem'])&&!isset($m['files']['windows/Install-PosWindows.ps1']),'bootstrap/runtime/private files excluded');
deny(fn()=>PosManagerRelease::build($src,'1.0.0',$commit,1,$out,$epoch),'manager build immutable');
$rt=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
$rk=fkey();$ck=fkey();$pk=fkey();$all=[$rk,$ck,$pk];
$root=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,
    'keys'=>array_map(static fn($k)=>['id'=>kid($k),'pem'=>fPem($k)],$all),'roles'=>['root'=>['keyids'=>[kid($rk)],'threshold'=>1],'catalog'=>['keyids'=>[kid($ck)],'threshold'=>1],'package'=>['keyids'=>[kid($pk)],'threshold'=>1]]],$rk);
$anchor=hash('sha256',$root);
put($install.'/control/installed.json',json_encode(['state'=>'ready_local_only','sequence'=>1,'release'=>'3.4.5-lab-'.str_repeat('c',40),'database'=>'pos_fixture']));
put($install.'/data/marker','untouched');put($install.'/runtime/marker','untouched');put($install.'/config/tls/marker','untouched');
function delivery(array $build,int $seq,string $previous,int $catVersion):string{
    global $r,$now,$rt,$schema,$pk,$ck;
    $dir=$build['directory'];$m=PosManagerRelease::inspect($dir.'/release.zip',$dir.'/manifest.json');
    $p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,
        'release_id'=>$m['id'],'version'=>$m['version'],'source_commit'=>$m['commit'],'sequence'=>$seq,'package_type'=>'manager','visibility'=>'private','approval_sha256'=>str_repeat('b',64),'notes'=>'Disposable manager fixture',
        'archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>hash_file('sha256',$dir.'/manifest.json'),
        'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>$previous,'manager_max'=>$previous,'runtime_min'=>$rt,'runtime_max'=>$rt,
        'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>$seq-1,'from_sequence_max'=>$seq-1]];
    $pkg=PosUpdateTrust::sign($p,$pk);
    $catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>$catVersion,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+3600,
        'packages'=>[['release_id'=>$p['release_id'],'package_type'=>'manager','sequence'=>$seq,'visibility'=>'private','envelope_sha256'=>hash('sha256',$pkg),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']]]],$ck);
    $d=$r.'/delivery-'.$catVersion;mkdir($d);put($d.'/package.json',$pkg);put($d.'/catalog.json',$catalog);copy($dir.'/release.zip',$d.'/release.zip');copy($dir.'/manifest.json',$d.'/manifest.json');return $d;
}
function health(string $install,array $prep):void{put($install.'/control/manager-work-'.$prep['transaction'].'/health.json',can(['verified'=>true,'manifest_sha256'=>$prep['candidate']['manifest_sha256']]));}
$d1=delivery($one,1,'0.0.0',1);
deny(fn()=>PosManagerControl::bootstrap($install,$root,str_repeat('0',64),'beta',$rt,$schema,$d1,$now),'wrong independent root rejected');
$p=PosManagerControl::bootstrap($install,$root,$anchor,'beta',$rt,$schema,$d1,$now);
check(!is_file($install.'/control/update-trust.json'),'first manager remains inactive before health and commit');
deny(fn()=>PosManagerControl::commit($install,$p['transaction'],$schema,$now),'missing health proof denies commit');
health($install,$p);$c=PosManagerControl::commit($install,$p['transaction'],$schema,$now);
check($c['manager']['version']==='1.0.0'&&PosManagerControl::current($install)['active'],'bootstrap manager pointer committed');
deny(fn()=>PosManagerControl::bootstrap($install,$root,$anchor,'beta',$rt,$schema,$d1,$now),'cannot rebootstrap existing trust');
deny(fn()=>PosManagerControl::prepare($install,$d1,$schema,$now),'manager replay refused');
put($src.'/windows/Get-PosWindowsStatus.ps1','fixture version 2');
$two=PosManagerRelease::build($src,'2.0.0',str_repeat('d',40),2,$out,$epoch);
$d2=delivery($two,2,'1.0.0',2);
put($install.'/control/runtime-pending.json','fixture');
deny(fn()=>PosManagerControl::prepare($install,$d2,$schema,$now),'manager update refuses pending runtime transaction');
unlink($install.'/control/runtime-pending.json');
$raw=file_get_contents($d2.'/release.zip');put($d2.'/release.zip',str_repeat('x',strlen($raw)));
deny(fn()=>PosManagerControl::prepare($install,$d2,$schema,$now),'corrupt manager rejected');put($d2.'/release.zip',$raw);
$p=PosManagerControl::prepare($install,$d2,$schema,$now);
check(PosManagerControl::current($install)['version']==='1.0.0','candidate never active during preparation');
check(PosManagerControl::recover($install)['state']==='aborted'&&PosManagerControl::current($install)['version']==='1.0.0','interrupted pointer before commit retains old manager');
$p=PosManagerControl::prepare($install,$d2,$schema,$now);health($install,$p);
$t=$p['candidate']['path'].'/windows/Get-PosWindowsStatus.ps1';$orig=file_get_contents($t);put($t,'tamper');
deny(fn()=>PosManagerControl::commit($install,$p['transaction'],$schema,$now),'tampered staged manager refused before pointer switch');put($t,$orig);
PosManagerControl::commit($install,$p['transaction'],$schema,$now);
check(PosManagerControl::current($install)['version']==='2.0.0','manager 2 active after independent signed update');
// Simulate process loss after pointer replace but before terminal record rename.
$completion=$install.'/control/manager-work-'.$p['transaction'].'/committed.json';
rename($completion,$install.'/control/manager-pending.json');
check(PosManagerControl::recover($install)['state']==='committed'&&PosManagerControl::current($install)['version']==='2.0.0','committed pointer recovered forward after interrupted completion');
deny(fn()=>PosManagerControl::prepare($install,$d1,$schema,$now),'old catalog/manager rejected');
check(file_get_contents($install.'/data/marker')==='untouched'&&file_get_contents($install.'/runtime/marker')==='untouched'&&file_get_contents($install.'/config/tls/marker')==='untouched','data, runtime, TLS retained');
$t=PosManagerControl::current($install)['path'].'/windows/Get-PosWindowsStatus.ps1';put($t,'tampered active');
deny(fn()=>PosManagerControl::current($install),'launcher fails closed on changed active manager');
echo "Manager release acceptance: $n checks passed.".PHP_EOL;
