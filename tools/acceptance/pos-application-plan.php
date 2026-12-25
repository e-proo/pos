<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosApplicationPlan.php';
require dirname(__DIR__).'/deployment/PosUpdateJournal.php';
$r=sys_get_temp_dir().'/pos-plan-'.bin2hex(random_bytes(8));mkdir($r);
register_shutdown_function(static function()use($r):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($r);});
$n=0;
function check(bool $ok,string $s):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$s);echo 'PASS '.++$n.' '.$s.PHP_EOL;}
function deny(callable $f,string $s):void{try{$f();}catch(Throwable){check(true,$s);return;}check(false,$s);}
function put(string $p,string $s):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);file_put_contents($p,$s);}
$schema=20261224030000;
check(PosApplicationPlan::migrationVersion(['20170501000000','2026-12-24-030000'])===$schema,'migration watermark from actual ledger syntax');
deny(fn()=>PosApplicationPlan::migrationVersion([]),'missing migration ledger fails closed');
deny(fn()=>PosApplicationPlan::migrationVersion(['invalid']),'malformed ledger refuses update');
$a=$r.'/a';$b=$r.'/b';
foreach([$a,$b] as $d){foreach(['.env.example','composer.lock','spark','public/.htaccess','app/Config/Paths.php','app/Database/Migrations/20261224030000_Test.php'] as $p)put($d.'/'.$p,'fixture '.$p);}
put($b.'/app/Views/test.php','new view');
$none=['compatibility'=>['migration'=>'none','schema_to'=>$schema]];
check(PosApplicationPlan::choose($none,$a,$b,$schema)['mode']==='fast','view-only changes use fast qualified path');
foreach(['app/Config/Paths.php','app/Database/Migrations/20261224030000_Test.php','composer.lock','public/.htaccess'] as $p){
    $orig=file_get_contents($b.'/'.$p);put($b.'/'.$p,'modified');deny(fn()=>PosApplicationPlan::choose($none,$a,$b,$schema),'fast rejects changed '.$p);put($b.'/'.$p,$orig);
}
put($b.'/app/Database/Migrations/20261225010000_Test.php','new migration');
deny(fn()=>PosApplicationPlan::choose($none,$a,$b,$schema),'unannounced migration cannot use fast path');
check(PosApplicationPlan::choose(['compatibility'=>['migration'=>'schema','schema_to'=>20261225010000]],$a,$b,$schema)['mode']==='comprehensive','signed schema migration requires isolated comprehensive path');
deny(fn()=>PosApplicationPlan::choose(['compatibility'=>['migration'=>'schema','schema_to'=>1]],$a,$b,$schema),'schema downgrade prohibited');
$original=['id'=>'1.0.0-'.str_repeat('a',40),'sequence'=>1,'database'=>'pos_original'];
$fast=['id'=>'1.0.1-'.str_repeat('b',40),'sequence'=>2,'database'=>'pos_original'];
deny(fn()=>PosUpdateJournal::begin($r,$original,$fast),'legacy journal cannot switch same database');
deny(fn()=>PosUpdateJournal::begin($r,$original,$fast,'fast','pos_original'),'same-source probe forbidden');
deny(fn()=>PosUpdateJournal::begin($r,$original,['id'=>$fast['id'],'sequence'=>2,'database'=>'pos_candidate_new'],'fast','pos_candidate_new'),'fast cannot activate probe DB');
$id=PosUpdateJournal::begin($r,$original,$fast,'fast','pos_candidate_probe')['transaction'];
$proof=str_repeat('a',64);
$j=PosUpdateJournal::inspect($r,$id);check($j['mode']==='fast'&&$j['probe_database']==='pos_candidate_probe'&&$j['candidate']['database']==='pos_original','fast journal binds isolated probe and unchanged live DB');
deny(fn()=>PosUpdateJournal::advance($r,$id,'committed',$proof),'cannot bypass precommit proof');
foreach(['maintenance_closed','backup_verified','candidate_restored','candidate_migrated','candidate_healthy','switching','switched_locked','committed'] as $step)PosUpdateJournal::advance($r,$id,$step,$proof);
check(PosUpdateJournal::inspect($r,$id)['state']==='committed','fast commit durable');
deny(fn()=>PosUpdateJournal::advance($r,$id,'rollback_pending',$proof),'fast cannot automatically roll back after commit');
$full=['id'=>'1.0.2-'.str_repeat('c',40),'sequence'=>3,'database'=>'pos_candidate_full'];
$next=PosUpdateJournal::begin($r,$fast,$full)['transaction'];
check(PosUpdateJournal::inspect($r,$next)['original']===$fast,'following full update starts from committed fast generation');
// Online catalog acceptance is anchored to the installed trust, not gateway claims.
$gateway=$r.'/gateway';$release='1.0.0-'.str_repeat('a',40);
mkdir($gateway.'/releases/'.$release,0700,true);mkdir($gateway.'/control/update-candidates',0700,true);
$keys=[];foreach(['root','catalog','package'] as $role){$keys[$role]=openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);}
$pems=[];$roles=[];foreach($keys as $role=>$key){$pem=openssl_pkey_get_details($key)['key'];$kid=PosUpdateTrust::publicKeyId($pem);$pems[]=['id'=>$kid,'pem'=>$pem];$roles[$role]=['keyids'=>[$kid],'threshold'=>1];}
$now=time();$rootRaw=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'keys'=>$pems,'roles'=>$roles],$keys['root']);
$anchor=hash('sha256',$rootRaw);PosUpdateTrustStore::initialize($gateway.'/control/update-trust',$rootRaw,$anchor,'beta',$now);
put($gateway.'/control/update-trust.json',PosUpdateTrust::canonical(['format'=>1,'domain'=>'beta','anchor_sha256'=>$anchor,'initial_schema_version'=>$schema,'manager_version'=>'1.0.0','manager_sequence'=>1,'runtime_versions'=>['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'],'runtime_sequence'=>1,'installer_sequence'=>1]));
put($gateway.'/control/installed.json',json_encode(['state'=>'ready_local_only','release'=>$release,'sequence'=>1,'schema_version'=>$schema,'database'=>'pos_fixture'],JSON_THROW_ON_ERROR));
$installedHash=hash_file('sha256',$gateway.'/control/installed.json');
$cat=['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>1,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+600,'packages'=>[]];
put($gateway.'/catalog1.json',PosUpdateTrust::sign($cat,$keys['catalog']));
check(PosApplicationPlan::acceptCatalog($gateway,$gateway.'/catalog1.json',$schema,$now)['catalog']['version']===1,'online catalog accepted under independently pinned installed root');
$cat['version']=2;put($gateway.'/wrong-role.json',PosUpdateTrust::sign($cat,$keys['package']));
deny(fn()=>PosApplicationPlan::acceptCatalog($gateway,$gateway.'/wrong-role.json',$schema,$now),'online catalog with wrong signing role denied');
put($gateway.'/catalog2.json',PosUpdateTrust::sign($cat,$keys['catalog']));
deny(fn()=>PosApplicationPlan::acceptCatalog($gateway,$gateway.'/catalog2.json',$schema+1,$now),'online catalog refuses mismatched actual migration ledger');
check(PosApplicationPlan::acceptCatalog($gateway,$gateway.'/catalog2.json',$schema,$now)['catalog']['version']===2,'new online catalog accepted');
deny(fn()=>PosApplicationPlan::acceptCatalog($gateway,$gateway.'/catalog1.json',$schema,$now),'online catalog replay denied');
check(hash_file('sha256',$gateway.'/control/installed.json')===$installedHash,'online catalog operations never switch active generation');
$runtime=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
$pkg=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'beta','root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+600,
    'release_id'=>'3.4.5-lab-preview-'.str_repeat('c',40),'version'=>'3.4.5-lab-preview','sequence'=>2,'source_commit'=>str_repeat('c',40),'package_type'=>'application',
    'visibility'=>'private','approval_sha256'=>str_repeat('a',64),'notes'=>'اختبار معلومات التحديث','archive_sha256'=>str_repeat('b',64),'archive_bytes'=>204800,
    'file_manifest_sha256'=>str_repeat('d',64),'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'1.0.0',
    'runtime_min'=>$runtime,'runtime_max'=>$runtime,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1]];
$signed=PosUpdateTrust::sign($pkg,$keys['package']);put($gateway.'/preview.json',$signed);
$cat['version']=3;$cat['packages']=[['release_id'=>$pkg['release_id'],'package_type'=>'application','sequence'=>2,'visibility'=>'private',
    'envelope_sha256'=>hash('sha256',$signed),'archive_bytes'=>$pkg['archive_bytes'],'archive_sha256'=>$pkg['archive_sha256']]];
put($gateway.'/catalog3.json',PosUpdateTrust::sign($cat,$keys['catalog']));
PosApplicationPlan::acceptCatalog($gateway,$gateway.'/catalog3.json',$schema,$now);
$before=PosUpdateTrustStore::status($gateway.'/control/update-trust',$anchor,$now)['state'];
$v=PosApplicationPlan::preview($gateway,$gateway.'/catalog3.json',$gateway.'/preview.json',$schema,$now);
check($v['notes']===$pkg['notes']&&$v['compatible']&&!$v['payload_verified']&&!$v['active']&&$v['archive_bytes']===204800,'signed Arabic release notes, exact size and compatibility preview without verified payload');
check($before===PosUpdateTrustStore::status($gateway.'/control/update-trust',$anchor,$now)['state'],'preview does not advance trusted package high-water');
$pkg['notes']='tampered';put($gateway.'/preview-wrong.json',PosUpdateTrust::sign($pkg,$keys['package']));
deny(fn()=>PosApplicationPlan::preview($gateway,$gateway.'/catalog3.json',$gateway.'/preview-wrong.json',$schema,$now),'preview rejects package not bound to catalog');
deny(fn()=>PosApplicationPlan::preview($gateway,$gateway.'/catalog3.json',$gateway.'/preview.json',$schema+1,$now),'preview rejects measured schema mismatch');
check(hash_file('sha256',$gateway.'/control/installed.json')===$installedHash,'preview leaves installed generation unchanged');
// Exact signed manifest-only preflight for offline and online capacity.
$files=[];
foreach(['app/Config/Paths.php','public/index.php','public/.htaccess','public/uploads/.htaccess','writable/.htaccess','writable/uploads/importCustomers.csv','.env.example','vendor/autoload.php','vendor/composer/installed.php','spark','composer.lock','LICENSE','public/resources/js/fixture.js'] as $path)$files[$path]=['bytes'=>1000,'sha256'=>str_repeat('e',64)];
ksort($files,SORT_STRING);
$manifest=['format'=>1,'id'=>$pkg['release_id'],'version'=>$pkg['version'],'commit'=>$pkg['source_commit'],'sequence'=>2,'archive_bytes'=>$pkg['archive_bytes'],'archive_sha256'=>$pkg['archive_sha256'],'files'=>$files];
$raw=json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
put($gateway.'/capacity-manifest.json',$raw);
$pkg['file_manifest_sha256']=hash('sha256',$raw);$pkg['notes']='Exact manifest capacity';
$signed=PosUpdateTrust::sign($pkg,$keys['package']);put($gateway.'/capacity-package.json',$signed);
$cat['version']=4;$cat['packages'][0]['envelope_sha256']=hash('sha256',$signed);put($gateway.'/capacity-catalog.json',PosUpdateTrust::sign($cat,$keys['catalog']));
$old=PosUpdateTrustStore::status($gateway.'/control/update-trust',$anchor,$now)['state'];
$size=PosApplicationPlan::preview($gateway,$gateway.'/capacity-catalog.json',$gateway.'/capacity-package.json',$schema,$now,$gateway.'/capacity-manifest.json');
check($size['expanded_bytes']===13000&&$size['archive_bytes']===204800&&$size['file_count']===13&&!$size['payload_verified']&&!$size['active'],'prospective signed manifest gives exact expanded and transfer sizes before payload');
check($old===PosUpdateTrustStore::status($gateway.'/control/update-trust',$anchor,$now)['state'],'prospective catalog/manifest preview leaves catalog and package observation untouched');
put($gateway.'/capacity-tampered.json',$raw.' ');
deny(fn()=>PosApplicationPlan::preview($gateway,$gateway.'/capacity-catalog.json',$gateway.'/capacity-package.json',$schema,$now,$gateway.'/capacity-tampered.json'),'changed signed manifest denied before payload');
$manifest['files']['public/resources/js/fixture.js']['bytes']=1073741824;
$rawBad=json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
put($gateway.'/capacity-oversize.json',$rawBad);$pkg['file_manifest_sha256']=hash('sha256',$rawBad);
$bad=PosUpdateTrust::sign($pkg,$keys['package']);put($gateway.'/capacity-bad-package.json',$bad);
$cat['packages'][0]['envelope_sha256']=hash('sha256',$bad);put($gateway.'/capacity-bad-catalog.json',PosUpdateTrust::sign($cat,$keys['catalog']));
deny(fn()=>PosApplicationPlan::preview($gateway,$gateway.'/capacity-bad-catalog.json',$gateway.'/capacity-bad-package.json',$schema,$now,$gateway.'/capacity-oversize.json'),'even signed oversized expanded manifest denied');
check($old===PosUpdateTrustStore::status($gateway.'/control/update-trust',$anchor,$now)['state']&&hash_file('sha256',$gateway.'/control/installed.json')===$installedHash,'denials leave trust and installed pointer unchanged');
echo "Application plan acceptance: $n checks passed.".PHP_EOL;
