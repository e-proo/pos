<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosApplicationPackage.php';

if(getenv('GITHUB_ACTIONS')!=='true'||PHP_OS_FAMILY!=='Windows'||$argc!==6)throw new RuntimeException('Disposable Windows CI fixture only: SOURCE ROOT LAB COMMIT EPOCH.');
[$script,$source,$install,$lab,$sha,$epoch]=$argv;
if(!preg_match('/\AC:\\\\POSLab[0-9]+\z/iD',$install)||!preg_match('/\A[a-f0-9]{40}\z/D',$sha)||!ctype_digit($epoch))throw new RuntimeException('Not a disposable installed Windows lab.');
$work=$install.'/control/pos48';$output=$lab.'/pos48-builds';
foreach([$work,$output] as $path){if(file_exists($path)||!mkdir($path,0700))throw new RuntimeException('Fixture path must be new.');}
$stage=$work.'/candidates';mkdir($stage,0700);
function requireOk(bool $ok,string $title):void{if(!$ok)throw new RuntimeException('FAIL '.$title);echo 'PASS '.$title.PHP_EOL;}
function fkey():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('Fixture key generation failed');}
function keyPem(OpenSSLAsymmetricKey $k):string{return openssl_pkey_get_details($k)['key'];}
function keyId(OpenSSLAsymmetricKey $k):string{return PosUpdateTrust::publicKeyId(keyPem($k));}
function hashF(string $p):string{return hash_file('sha256',$p);}
function store(string $p,string $raw):void{if(file_exists($p)||file_put_contents($p,$raw)!==strlen($raw))throw new RuntimeException('Fixture output failed');}
$installedPath=$install.'/control/installed.json';$native=json_decode(file_get_contents($installedPath),true,flags:JSON_THROW_ON_ERROR);
requireOk($native['sequence']===1,'fresh installer active generation 1');
$guarded=[$installedPath,$install.'/trust/release-public.pem',$install.'/runtime/apache/bin/httpd.exe',$install.'/runtime/php/php.exe',$install.'/runtime/mariadb/bin/mariadbd.exe',$install.'/releases/'.$native['release'].'/public/index.php'];
$before=array_map('hashF',$guarded);
// The installed service state is read-only; this separate fixture models the
// Beta context adapter planned for POS-49/50, not a real Beta migration.
$rt=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
$context=['domain'=>'beta','platform'=>'windows','architecture'=>'x64','manager_version'=>'1.0.0','runtime_versions'=>$rt,'schema_version'=>70,'sequences'=>['application'=>$native['sequence'],'manager'=>1,'runtime'=>1,'installer'=>1]];
$now=time();$rk=fkey();$ck=fkey();$pk=fkey();$keys=[$rk,$ck,$pk];
$root=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-60,'expires_at'=>$now+86400,
    'keys'=>array_map(static fn($k)=>['id'=>keyId($k),'pem'=>keyPem($k)],$keys),
    'roles'=>['root'=>['keyids'=>[keyId($rk)],'threshold'=>1],'catalog'=>['keyids'=>[keyId($ck)],'threshold'=>1],'package'=>['keyids'=>[keyId($pk)],'threshold'=>1]]],$rk);
$anchor=hash('sha256',$root);$trust=$work.'/trust';PosUpdateTrustStore::initialize($trust,$root,$anchor,'beta',$now);
$evidence=[];$old=null;
foreach([2,3] as $sequence){
    $version='3.4.5-beta.'.$sequence;
    $p=PosApplicationPackage::build($source,$version,$sha,$sequence,$output,(int)$epoch);
    $dir=$p['directory'];$m=PosRelease::inspectUnsignedApplication($dir.'/release.zip',$dir.'/manifest.json');
    requireOk($p['archive_bytes']<204415156/2,'application-only archive less than half reference installer, sequence '.$sequence);
    requireOk(!array_filter(array_keys($m['files']),static fn($path)=>preg_match('~^(runtime|management|config|data)/|\\.(?:exe|dll|msi)$~i',$path)),'no Apache/PHP/MariaDB/VC or installer management shipped');
    if($sequence===2){
        $rebuild=$output.'/rebuild';mkdir($rebuild,0700);
        $duplicate=PosApplicationPackage::build($source,$version,$sha,$sequence,$rebuild,(int)$epoch);
        foreach(['release.zip','manifest.json','sbom.cdx.json','build-evidence.json'] as $file)requireOk(hashF($dir.'/'.$file)===hashF($duplicate['directory'].'/'.$file),'same-input deterministic '.$file);
    }
    $approval=['format'=>1,'source_commit'=>$sha,'archive_sha256'=>$m['archive_sha256'],'file_manifest_sha256'=>hashF($dir.'/manifest.json'),
        'build_evidence_sha256'=>hashF($dir.'/build-evidence.json'),'sbom_sha256'=>hashF($dir.'/sbom.cdx.json'),'domain'=>'beta','root_version'=>1,
        'issued_at'=>$now-30,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Disposable Windows integration fixture only',
        'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'1.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,
        'schema_from_min'=>70,'schema_from_max'=>70,'schema_to'=>70,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>$sequence-1]];
    $approvalPath=$dir.'/fixture-approval.json';store($approvalPath,PosUpdateTrust::canonical($approval));
    $pmeta=PosApplicationPackage::compose($dir,$approvalPath);$package=PosUpdateTrust::sign($pmeta,$pk);
    $catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>$sequence-1,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[PosApplicationPackage::catalogEntry($package)]],$ck);
    $usb=$output.'/usb-'.$sequence;mkdir($usb,0700);
    store($usb.'/catalog.json',$catalog);store($usb.'/package.json',$package);copy($dir.'/release.zip',$usb.'/release.zip');copy($dir.'/manifest.json',$usb.'/manifest.json');
    $bundle=PosApplicationPackage::bundle($usb);
    $candidate=PosUpdateTrustStore::prepareApplication($trust,$anchor,$bundle['catalog'],$bundle['package'],$context,$bundle['archive'],$bundle['manifest'],$stage,time());
    requireOk($candidate['candidate']['active']===false&&$candidate['state']['observed']['application']['sequence']===$sequence,'same Beta root accepts candidate '.$sequence.' on live disposable install without activation');
    requireOk(PosUpdateTrustStore::recheckApplication($trust,$anchor,$catalog,$package,$context,$stage,time())['candidate']['verified'],'candidate tree rechecked '.$sequence);
    if($old!==null){
        $rejected=false;try{PosUpdateTrustStore::recheckApplication($trust,$anchor,$old[0],$old[1],$context,$stage,time());}catch(RuntimeException){$rejected=true;}
        requireOk($rejected,'stale catalog/candidate refused');
    }
    $old=[$catalog,$package];
    $evidence[]=['sequence'=>$sequence,'archive_bytes'=>$m['archive_bytes'],'sha256'=>$m['archive_sha256'],'files'=>count($m['files']),'ratio_reference'=>round($m['archive_bytes']/204415156,4)];
}
requireOk($before===array_map('hashF',$guarded),'actual installed generation, legacy key, active app and runtime binaries unchanged');
requireOk(count(glob($stage.'/*'))===2,'both independent candidates staged, neither applied');
store($lab.'/pos48-evidence.json',json_encode(['source_commit'=>$sha,'fixture'=>'disposable-native-windows','accepted_inactive_candidates'=>$evidence,'reference_installer_bytes'=>204415156,'runtime_unchanged'=>true,'activation_attempted'=>false,'fixture_context_only'=>true],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
