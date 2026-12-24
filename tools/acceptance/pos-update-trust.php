<?php

declare(strict_types=1);
require dirname(__DIR__) . '/deployment/PosUpdateTrustStore.php';

$dir=sys_get_temp_dir().'/pos-trust-test-'.bin2hex(random_bytes(10));
mkdir($dir,0700);
register_shutdown_function(static function()use($dir):void{
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($dir);
});
$count=0;
function pass(bool $ok,string $name):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$count.': '.$name.PHP_EOL;}
function reject(callable $fn,string $name,?string $reason=null):void{
    try{$fn();}catch(Throwable $e){pass($reason===null||str_contains($e->getMessage(),$reason),$name.' ('.$e->getMessage().')');return;}pass(false,$name);
}
function fixtureKey(int $bits=3072):OpenSSLAsymmetricKey{
    $key=openssl_pkey_new(['private_key_bits'=>$bits,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
    if(!$key)throw new RuntimeException('Disposable fixture key generation failed.');
    return $key;
}
function publicPem(OpenSSLAsymmetricKey $key):string{return openssl_pkey_get_details($key)['key'];}
function kid(OpenSSLAsymmetricKey $key):string{return PosUpdateTrust::publicKeyId(publicPem($key));}
function multi(array $m,array $keys):string{$raw=null;foreach($keys as $key)$raw=PosUpdateTrust::sign($m,$key,$raw);return $raw;}
function put(string $path,string $bytes):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$bytes);}
function rootMeta(string $domain,int $version,int $now,array $roots,OpenSSLAsymmetricKey $catalog,OpenSSLAsymmetricKey $package):array{
    $all=array_merge($roots,[$catalog,$package]);
    return ['format'=>1,'kind'=>'root','product'=>'pos','domain'=>$domain,'version'=>$version,'issued_at'=>$now-60,'expires_at'=>$now+300*86400,
        'keys'=>array_map(static fn($key)=>['id'=>kid($key),'pem'=>publicPem($key)],$all),
        'roles'=>['root'=>['keyids'=>array_map('kid',$roots),'threshold'=>count($roots)],'catalog'=>['keyids'=>[kid($catalog)],'threshold'=>1],'package'=>['keyids'=>[kid($package)],'threshold'=>1]]];
}
function catalogMeta(string $domain,int $root,int $version,int $now,array $packages):array{
    return ['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>$domain,'version'=>$version,'root_version'=>$root,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>$packages];
}
function catalogEntry(array $p,string $signed):array{
    return ['release_id'=>$p['release_id'],'package_type'=>$p['package_type'],'sequence'=>$p['sequence'],'visibility'=>$p['visibility'],'envelope_sha256'=>hash('sha256',$signed),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']];
}
function changed(array $data,string $key,mixed $value):array{$data[$key]=$value;return $data;}

$now=time();
$a=fixtureKey();$b=fixtureKey();$c=fixtureKey();$d=fixtureKey();$e=fixtureKey();$f=fixtureKey();$g=fixtureKey();$untrusted=fixtureKey();

$root1Meta=rootMeta('stable',1,$now,[$a,$b],$c,$d);
$root1=multi($root1Meta,[$a,$b]);$anchor=hash('sha256',$root1);
$state=PosUpdateTrust::bootstrap($root1,$anchor,'stable',$now);
pass($state['root_version']===1&&$state['catalog_version']===0,'independent root pin and stable threshold accepted');
reject(fn()=>PosUpdateTrust::bootstrap($root1,str_repeat('0',64),'stable',$now),'wrong independent fingerprint rejected','fingerprint');
reject(fn()=>PosUpdateTrust::bootstrap($root1,$anchor,'beta',$now),'stable root cannot initialize beta','domain');
$one=multi($root1Meta,[$a]);
reject(fn()=>PosUpdateTrust::bootstrap($one,hash('sha256',$one),'stable',$now),'stable root threshold cannot be bypassed','threshold');
$weakMeta=rootMeta('stable',1,$now,[$a],$c,$d);$weak=multi($weakMeta,[$a]);
reject(fn()=>PosUpdateTrust::bootstrap($weak,hash('sha256',$weak),'stable',$now),'stable root requires at least two keys','threshold');
$shared=$root1Meta;$shared['roles']['catalog']['keyids']=[kid($a)];$sharedRaw=multi($shared,[$a,$b]);
reject(fn()=>PosUpdateTrust::bootstrap($sharedRaw,hash('sha256',$sharedRaw),'stable',$now),'cross-role signer reuse rejected','cross-role');
$dup=$root1Meta;$dup['keys'][]=$dup['keys'][0];$dupRaw=multi($dup,[$a,$b]);
reject(fn()=>PosUpdateTrust::bootstrap($dupRaw,hash('sha256',$dupRaw),'stable',$now),'duplicated key identity rejected','duplicate');
reject(fn()=>PosUpdateTrust::publicKeyId('-----BEGIN PRIVATE KEY-----'),'private material cannot be used as a public identity');
reject(fn()=>PosUpdateTrust::publicKeyId(publicPem($a)."-----BEGIN PRIVATE KEY-----\nfixture"),'trailing private material cannot be included in a public key','extra material');
$weakKey=fixtureKey(2048);
reject(fn()=>PosUpdateTrust::publicKeyId(publicPem($weakKey)),'RSA 2048 rejected','RSA');
$mut=json_decode($root1,true);$mut['signatures'][0]['sig']=str_repeat('A',512);$tampered=PosUpdateTrust::canonical($mut);
reject(fn()=>PosUpdateTrust::bootstrap($tampered,hash('sha256',$tampered),'stable',$now),'invalid signature rejected','signature');
$duplicateJson=str_replace('{"payload":','{"payload":"duplicate","payload":',$root1);
reject(fn()=>PosUpdateTrust::bootstrap($duplicateJson,hash('sha256',$duplicateJson),'stable',$now),'duplicate JSON object key rejected','Noncanonical');
reject(fn()=>PosUpdateTrust::sign($root1Meta,$a,$root1),'duplicate signature co-sign rejected','repeat');
reject(fn()=>PosUpdateTrust::sign(changed($root1Meta,'version',2),$e,$root1),'co-signing different bytes refused','different');
$betaMeta=rootMeta('beta',1,$now,[$e],$f,$g);$beta=multi($betaMeta,[$e]);
pass(PosUpdateTrust::bootstrap($beta,hash('sha256',$beta),'beta',$now)['domain']==='beta','independent beta trust valid');
$labMeta=rootMeta('lab',1,$now,[$untrusted],$c,$d);$lab=multi($labMeta,[$untrusted]);
pass(PosUpdateTrust::bootstrap($lab,hash('sha256',$lab),'lab',$now)['domain']==='lab','lab trust is explicit');
reject(fn()=>PosUpdateTrust::bootstrap($lab,hash('sha256',$lab),'stable',$now),'lab trust cannot silently become stable','domain');

$src=$dir.'/source';$out=$dir.'/output';mkdir($out);
foreach(['app/Config/Paths.php','public/index.php','public/.htaccess','writable/.htaccess','.env.example','vendor/autoload.php','spark','composer.lock','LICENSE','public/resources/js/app.js','public/uploads/.htaccess','writable/uploads/importCustomers.csv'] as $path)put($src.'/'.$path,'fixture:'.$path);
put($src.'/vendor/composer/installed.php','<?php return ["root"=>["dev"=>false]];');
put($src.'/.env','PRIVATE FIXTURE MARKER');
openssl_pkey_export($d,$private);put($dir.'/legacy-private.pem',$private);unset($private);
$commit=str_repeat('a',40);
$artifact=PosRelease::build($src,'1.0.0',$commit,2,$out,$dir.'/legacy-private.pem');
unlink($dir.'/legacy-private.pem');
$p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'stable','root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,'release_id'=>$artifact['id'],'version'=>'1.0.0','source_commit'=>$commit,'sequence'=>2,'package_type'=>'application','visibility'=>'private','approval_sha256'=>str_repeat('b',64),'notes'=>'تحديث تجريبي معتمد','archive_sha256'=>hash_file('sha256',$artifact['archive']),'archive_bytes'=>filesize($artifact['archive']),'file_manifest_sha256'=>hash_file('sha256',$artifact['manifest']),
    'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'2.0.0','runtime_min'=>['apache'=>'2.4.70','mariadb'=>'11.8.0','php'=>'8.4.28','vc'=>'14.52.37025.0'],'runtime_max'=>['apache'=>'2.5.0','mariadb'=>'11.9.0','php'=>'8.4.99','vc'=>'15.0.0.0'],'schema_from_min'=>70,'schema_from_max'=>70,'schema_to'=>70,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1]];
$pRaw=multi($p,[$d]);$catMeta=catalogMeta('stable',1,1,$now,[catalogEntry($p,$pRaw)]);$cat=multi($catMeta,[$c]);
$installed=['domain'=>'stable','platform'=>'windows','architecture'=>'x64','manager_version'=>'1.0.0','runtime_versions'=>['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'],'schema_version'=>70,'sequences'=>['application'=>1,'manager'=>1,'runtime'=>1,'installer'=>1]];
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state,$installed,'application',$now),'unaccepted catalog cannot authorize package','first');
$accepted=PosUpdateTrust::acceptCatalog($root1,$cat,$state,$now);
$state1=$accepted['state'];
$auth=PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,$installed,'application',$now);
PosUpdateTrust::verifyPayloadFiles($auth['package'],$artifact['archive'],$artifact['manifest']);
pass(PosRelease::verifyBoundApplication($artifact['archive'],$artifact['manifest'],$auth['package'])['verified'],'real application ZIP and each bound file verified');
pass($auth['state']['observed']['application']['sequence']===2&&$installed['sequences']['application']===1,'download observation does not mark app installed');
pass(!file_exists($src.'/active.json'),'verification never activates a release');
reject(fn()=>PosUpdateTrust::acceptCatalog($root1,multi($catMeta,[$d]),$state,$now),'package signer cannot authorize a catalog','role');
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,multi($p,[$c]),$state1,$installed,'application',$now),'catalog signer cannot authorize a package','role');
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,multi($p,[$untrusted]),$state1,$installed,'application',$now),'untrusted signer rejected','role');
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,$installed,'manager',$now),'wrong expected component type rejected','role');
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,changed($installed,'domain','beta'),'application',$now),'different device channel rejected','identity');
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,changed($installed,'architecture','arm64'),'application',$now),'wrong architecture rejected','identity');
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,changed($installed,'manager_version','0.9.0'),'application',$now),'older manager rejected','manager version');
$wrongRuntime=$installed;$wrongRuntime['runtime_versions']['php']='8.3.1';
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,$wrongRuntime,'application',$now),'unsupported PHP runtime rejected','php');
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,changed($installed,'schema_version',69),'application',$now),'unsupported schema rejected','schema');
$downgrade=$installed;$downgrade['sequences']['application']=2;
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat,$pRaw,$state1,$downgrade,'application',$now),'installed sequence replay rejected','downgrade');
reject(fn()=>PosUpdateTrust::acceptCatalog($root1,$cat,$state1,$now-301),'backwards system clock rejected','Clock');
reject(fn()=>PosUpdateTrust::acceptCatalog($root1,$cat,$state1,$now+3601),'expired catalog rejected','Expired');
$cat2=multi(catalogMeta('stable',1,2,$now,[catalogEntry($p,$pRaw)]),[$c]);$state2=PosUpdateTrust::acceptCatalog($root1,$cat2,$auth['state'],$now)['state'];
reject(fn()=>PosUpdateTrust::acceptCatalog($root1,$cat,$state2,$now),'old signed catalog replay rejected','Replayed');
$replaced=multi(catalogMeta('stable',1,2,$now,[]),[$c]);
reject(fn()=>PosUpdateTrust::acceptCatalog($root1,$replaced,$state2,$now),'same catalog version different hash rejected','Replayed');
$alterP=changed($p,'notes','Altered but signed notes');$alterRaw=multi($alterP,[$d]);
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat2,$alterRaw,$state2,$installed,'application',$now),'mix-and-match target envelope not listed rejected','bound');
$cat3=multi(catalogMeta('stable',1,3,$now,[catalogEntry($alterP,$alterRaw)]),[$c]);$state3=PosUpdateTrust::acceptCatalog($root1,$cat3,$state2,$now)['state'];
reject(fn()=>PosUpdateTrust::authorizePackage($root1,$cat3,$alterRaw,$state3,$installed,'application',$now),'same previously observed package sequence changed rejected','observed');
$dupcat=multi(catalogMeta('stable',1,4,$now,[catalogEntry($p,$pRaw),catalogEntry($p,$pRaw)]),[$c]);
reject(fn()=>PosUpdateTrust::acceptCatalog($root1,$dupcat,$state3,$now),'duplicate catalog target rejected','Duplicate');
function authorizeVariant(array $v,array $state,string $root,OpenSSLAsymmetricKey $catalogKey,OpenSSLAsymmetricKey $packageKey,array $installed,int $now,string $expected='application'):array{
    $signed=multi($v,[$packageKey]);$catalog=multi(catalogMeta($v['domain'],$v['root_version'],$state['catalog_version']+1,$now,[catalogEntry($v,$signed)]),[$catalogKey]);
    $s=PosUpdateTrust::acceptCatalog($root,$catalog,$state,$now)['state'];
    return PosUpdateTrust::authorizePackage($root,$catalog,$signed,$s,$installed,$expected,$now);
}
reject(fn()=>authorizeVariant(changed($p,'expires_at',$now-1),$state,$root1,$c,$d,$installed,$now),'expired package rejected','Expired');
reject(fn()=>authorizeVariant(changed($p,'product','other'),$state,$root1,$c,$d,$installed,$now),'wrong product rejected','product');
reject(fn()=>authorizeVariant(changed($p,'source_commit',str_repeat('d',40)),$state,$root1,$c,$d,$installed,$now),'package commit identity mismatch rejected','source');
$badMig=$p;$badMig['compatibility']['schema_to']=71;
reject(fn()=>authorizeVariant($badMig,$state,$root1,$c,$d,$installed,$now),'no-migration package cannot change schema','migration');
$wrongFrom=$p;$wrongFrom['compatibility']['from_sequence_min']=0;$wrongFrom['compatibility']['from_sequence_max']=0;
reject(fn()=>authorizeVariant($wrongFrom,$state,$root1,$c,$d,$installed,$now),'wrong upgrade base rejected','base');
$public=changed($p,'visibility','public');
pass(authorizeVariant($public,$state,$root1,$c,$d,$installed,$now)['package']['visibility']==='public','public delivery obeys same signed trust checks');
$betaP=$p;$betaP['version']='1.0.0-beta';$betaP['release_id']='1.0.0-beta-'.$commit;
reject(fn()=>authorizeVariant($betaP,$state,$root1,$c,$d,$installed,$now),'beta release with stable signer still rejected in stable domain','beta');
$manager=changed($p,'package_type','manager');
pass(authorizeVariant($manager,$state,$root1,$c,$d,$installed,$now,'manager')['package']['package_type']==='manager','manager compatibility authorized separately');
$installer=changed($p,'package_type','installer');
reject(fn()=>authorizeVariant($installer,$state,$root1,$c,$d,$installed,$now,'installer'),'fresh installer refuses an existing installation','overwrite');
put($dir.'/wrong.zip',str_repeat('x',$p['archive_bytes']));
reject(fn()=>PosUpdateTrust::verifyPayloadFiles($p,$dir.'/wrong.zip',$artifact['manifest']),'same-size corrupt ZIP rejected','digest');
put($dir.'/wrong-manifest.json',file_get_contents($artifact['manifest']).' ');
reject(fn()=>PosUpdateTrust::verifyPayloadFiles($p,$artifact['archive'],$dir.'/wrong-manifest.json'),'altered file manifest rejected','digest');
$manifest=json_decode(file_get_contents($artifact['manifest']),true);
foreach(['../outside.php','public/CON.txt','public/index.php:ads','public/INDEX.php','public/uploads/customer.png','public/.env','writable/backup/db.sql'] as $idx=>$unsafe){
    $bad=$manifest;$bad['files'][$unsafe]=['bytes'=>1,'sha256'=>str_repeat('e',64)];
    $file=$dir.'/bad-'.$idx.'.json';put($file,json_encode($bad,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
    $bound=changed($p,'file_manifest_sha256',hash_file('sha256',$file));
    reject(fn()=>PosRelease::verifyBoundApplication($artifact['archive'],$file,$bound),'signed file manifest rejects unsafe path '.$unsafe);
}

// Dual-threshold rotation; package and catalog role keys are replaced.
$root2Meta=rootMeta('stable',2,$now+1,[$b,$e],$f,$g);
$root2=multi($root2Meta,[$a,$b,$e]);
$rotated=PosUpdateTrust::rotate($root1,$root2,$state3,$now+1);
pass($rotated['root_version']===2&&$rotated['catalog_version']===3&&$rotated['observed']['application']['sequence']===2,'dual root rotation preserves all high-water marks');
$onlyNew=multi($root2Meta,[$b,$e]);
reject(fn()=>PosUpdateTrust::rotate($root1,$onlyNew,$state1,$now+1),'new-root-only self authorization refused','threshold');
$onlyOld=multi($root2Meta,[$a,$b]);
reject(fn()=>PosUpdateTrust::rotate($root1,$onlyOld,$state1,$now+1),'old-root-only authorization refused','threshold');
$skip=multi(changed($root2Meta,'version',3),[$a,$b,$e]);
reject(fn()=>PosUpdateTrust::rotate($root1,$skip,$state1,$now+1),'skipped root version rejected','Nonsequential');
reject(fn()=>PosUpdateTrust::acceptCatalog($root2,$cat3,$rotated,$now+1),'catalog signed by revoked role key refused','role');
$after=changed($p,'root_version',2);$after['sequence']=3;$after['compatibility']['from_sequence_max']=2;
$afterSigned=multi($after,[$g]);$cat4=multi(catalogMeta('stable',2,4,$now+1,[catalogEntry($after,$afterSigned)]),[$f]);
$nextState=PosUpdateTrust::acceptCatalog($root2,$cat4,$rotated,$now+1)['state'];
pass(PosUpdateTrust::authorizePackage($root2,$cat4,$afterSigned,$nextState,$installed,'application',$now+1)['package']['sequence']===3,'new delegated signing keys accept newer release metadata');
$oldPackage=multi($after,[$d]);
reject(fn()=>PosUpdateTrust::authorizePackage($root2,$cat4,$oldPackage,$nextState,$installed,'application',$now+1),'revoked package signer cannot authorize','role');

// Persistent tests use real files, a fresh disposable trust directory and no system data.
$store=$dir.'/trust';PosUpdateTrustStore::initialize($store,$root1,$anchor,'stable',$now);
reject(fn()=>PosUpdateTrustStore::initialize($store,$root1,$anchor,'stable',$now),'existing trust journal cannot be reinitialized','new dedicated');
PosUpdateTrustStore::acceptCatalog($store,$anchor,$cat,$now);
$busy=fopen($store.'/.lock','r+b');flock($busy,LOCK_EX);
try{reject(fn()=>PosUpdateTrustStore::status($store,$anchor,$now),'second trust operation cannot overlap current verification','busy');}
finally{flock($busy,LOCK_UN);fclose($busy);}
$verified=PosUpdateTrustStore::verifyApplication($store,$anchor,$cat,$pRaw,$installed,$artifact['archive'],$artifact['manifest'],$now);
pass($verified['verified']['verified']&&PosUpdateTrustStore::status($store,$anchor,$now)['state']['observed']['application']['sequence']===2,'persisted verified package high-water survives reload');
PosUpdateTrustStore::acceptCatalog($store,$anchor,$cat2,$now);
reject(fn()=>PosUpdateTrustStore::acceptCatalog($store,$anchor,$cat,$now),'persistent catalog replay rejected','Replayed');
PosUpdateTrustStore::rotate($store,$anchor,$root2,$now+1);
pass(PosUpdateTrustStore::status($store,$anchor,$now+1)['state']['root_version']===2,'persistent dual-threshold root rotation replays safely');
reject(fn()=>PosUpdateTrustStore::status($store,str_repeat('9',64),$now+1),'persistent anchor cannot be replaced','fingerprint');
$broken=$dir.'/broken';PosUpdateTrustStore::initialize($broken,$root1,$anchor,'stable',$now);put($broken.'/.pending-fixture','interrupted');
reject(fn()=>PosUpdateTrustStore::status($broken,$anchor,$now),'interrupted append fails closed','Unexpected');
$gap=$dir.'/gap';PosUpdateTrustStore::initialize($gap,$root1,$anchor,'stable',$now);PosUpdateTrustStore::acceptCatalog($gap,$anchor,$cat,$now);rename($gap.'/record-00000002.json',$gap.'/record-00000003.json');
reject(fn()=>PosUpdateTrustStore::status($gap,$anchor,$now),'journal gap fails closed','gap');
$tail=$dir.'/tail';PosUpdateTrustStore::initialize($tail,$root1,$anchor,'stable',$now);PosUpdateTrustStore::acceptCatalog($tail,$anchor,$cat,$now);unlink($tail.'/record-00000002.json');
reject(fn()=>PosUpdateTrustStore::status($tail,$anchor,$now),'last record removed but protected checkpoint remains: reject','checkpoint');
$expiredRootMeta=$root1Meta;$expiredRootMeta['expires_at']=$now+60;$expiredRoot=multi($expiredRootMeta,[$a,$b]);$expiredState=PosUpdateTrust::bootstrap($expiredRoot,hash('sha256',$expiredRoot),'stable',$now);
reject(fn()=>PosUpdateTrust::acceptCatalog($expiredRoot,$cat,$expiredState,$now+61),'expired root cannot approve catalog','Expired');
$nextMeta=rootMeta('stable',2,$now+61,[$b,$e],$f,$g);
$nextSigned=multi($nextMeta,[$a,$b,$e]);
pass(PosUpdateTrust::rotate($expiredRoot,$nextSigned,$expiredState,$now+61)['root_version']===2,'expired pinned root authorizes only sequential dual-threshold root recovery');

// Command-line entry point, separate process (wrapper may be supplied for a
// portable PHP environment). No production private keys or fixture key output.
$php=getenv('POS_TEST_PHP')?:PHP_BINARY;$cli=dirname(__DIR__).'/deployment/pos-update-trust.php';
function command(array $args):array{
    global $php,$cli;
    $p=proc_open(array_merge([$php,$cli],$args),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('Cannot launch CLI fixture.');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($p);return [$code,$out,$err];
}
put($dir.'/root.json',$root1);put($dir.'/catalog.json',$cat);put($dir.'/package.json',$pRaw);put($dir.'/context.json',PosUpdateTrust::canonical($installed));
$cliStore=$dir.'/cli-trust';
pass(command(['initialize',$cliStore,$dir.'/root.json',$anchor,'stable'])[0]===0,'CLI initializes trusted root using independent pin');
pass(command(['accept-catalog',$cliStore,$anchor,$dir.'/catalog.json'])[0]===0,'CLI accepts signed catalog');
$cliResult=command(['verify-application',$cliStore,$anchor,$dir.'/catalog.json',$dir.'/package.json',$dir.'/context.json',$artifact['archive'],$artifact['manifest']]);
pass($cliResult[0]===0&&json_decode($cliResult[1],true)['verified']['verified'],'CLI verifies real signed application in separate process');
pass(command(['status',$cliStore,str_repeat('0',64)])[0]!==0,'CLI refuses changed independent trust anchor');
put($dir.'/unsigned-payload.json',PosUpdateTrust::canonical($p));
openssl_pkey_export($d,$plainPem);put($dir.'/plain.pem',$plainPem);unset($plainPem);
pass(command(['sign',$dir.'/unsigned-payload.json',$dir.'/unapproved.json',$dir.'/plain.pem'])[0]!==0&&!is_file($dir.'/unapproved.json'),'stable CLI signer refuses an unencrypted disposable signing key');
$passphrase=bin2hex(random_bytes(20));openssl_pkey_export($d,$encrypted,$passphrase);put($dir.'/encrypted.pem',$encrypted);unset($encrypted);
putenv('POS_UPDATE_SIGNING_PASSPHRASE='.$passphrase);$signResult=command(['sign',$dir.'/unsigned-payload.json',$dir.'/signed-cli.json',$dir.'/encrypted.pem']);putenv('POS_UPDATE_SIGNING_PASSPHRASE');unset($passphrase);
pass($signResult[0]===0&&!str_contains($signResult[1],'PRIVATE KEY')&&PosUpdateTrust::payload(file_get_contents($dir.'/signed-cli.json'))['release_id']===$p['release_id'],'CLI signs from encrypted fixture key without emitting private key');
function keyCommand(array $args,string $input):array{
    global $php;
    $script=dirname(__DIR__).'/deployment/pos-update-key.php';
    $process=proc_open(array_merge([$php,$script],$args),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot launch key fixture CLI.');
    fwrite($pipes[0],$input);fclose($pipes[0]);
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($process),$out,$err];
}
$ceremony=$dir.'/ceremony';$recovery=$dir.'/key-recovery';mkdir($ceremony,0700);mkdir($recovery,0700);
$fixturePhrase=bin2hex(random_bytes(20));$stdin=$fixturePhrase."\n".$fixturePhrase."\n";
// Windows CLI requires the ACL wrapper; exercised separately by native
// PowerShell acceptance. This fixture directory belongs to disposable CI.
if(PHP_OS_FAMILY==='Windows')putenv('POS_UPDATE_KEY_WIN_ACL_VERIFIED=1');
$generated=keyCommand(['generate',$ceremony,'3072'],$stdin);
pass($generated[0]===0&&!str_contains($generated[1],'PRIVATE KEY')&&str_starts_with(file_get_contents($ceremony.'/private.pem'),'-----BEGIN ENCRYPTED PRIVATE KEY-----'),'offline key ceremony writes encrypted key only to private directory');
$wrong=keyCommand(['verify',$ceremony],str_repeat('wrong_',5)."\n".str_repeat('wrong_',5)."\n");
pass($wrong[0]!==0,'wrong recovery passphrase refused');
pass(keyCommand(['generate',$ceremony,'3072'],$stdin)[0]!==0,'key ceremony refuses to overwrite existing keys');
foreach(['private.pem','public.pem','key-id.txt'] as $name){copy($ceremony.'/'.$name,$recovery.'/'.$name);if(PHP_OS_FAMILY!=='Windows')chmod($recovery.'/'.$name,0600);}
$recovered=keyCommand(['verify',$recovery],$stdin);
pass($recovered[0]===0&&json_decode($recovered[1],true)['public_key_id']===json_decode($generated[1],true)['public_key_id'],'independent encrypted key copy verified with identical fingerprint');
if(PHP_OS_FAMILY==='Windows')putenv('POS_UPDATE_KEY_WIN_ACL_VERIFIED');
unset($stdin,$fixturePhrase);
echo "POS update trust acceptance: $count checks passed.".PHP_EOL;
