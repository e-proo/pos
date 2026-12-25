<?php

declare(strict_types=1);

// Reuse only the fully verified synthetic package fixture, not native runtime.
require __DIR__.'/pos-runtime-package.php';
require dirname(__DIR__).'/deployment/PosRuntimeControl.php';

$baseChecks=$n;
$descriptor=$install.'/control/update-trust.json';$original=file_get_contents($descriptor);
$gate=$install.'/config/apache/update-block.flag';
$target=$rt;$target['php']='8.4.29';
$financial=str_repeat('a',64);
function advanceRuntime(string $id,string $phase,array $proof):array{
    global $install;return PosRuntimeControl::advance($install,$id,$phase,['transaction'=>$id]+$proof);
}
function beginRuntime():array{global $install,$delivery,$schema,$rt,$now;return PosRuntimeControl::begin($install,$delivery,$schema,$rt,$now);}
function openGate(string $id):void{global $gate;put($gate,json_encode(['transaction'=>$id,'since'=>gmdate('c')],JSON_THROW_ON_ERROR));}
function probe(string $id):void{global $target,$p;advanceRuntime($id,'probe_verified',['manifest_sha256'=>$p['candidate']['manifest_sha256'],'runtime_versions'=>$target,'isolated'=>true,'http_ready'=>true]);}
function backup(string $id):void{
    global $financial,$install,$p;openGate($id);advanceRuntime($id,'maintenance_closed',['open_shifts'=>0,'web_stopped'=>true]);
    advanceRuntime($id,'backup_verified',['verified'=>true,'backup_sha256'=>str_repeat('b',64),'financial_digest'=>$financial]);
    $plan=$install.'/control/runtime-work-'.$id.'/native-swap.json';
    deny(fn()=>advanceRuntime($id,'switching',['rollback_material_ready'=>true,'candidate_rechecked'=>true]),'switching without native plan digest denied');
    put($plan,can(['transaction'=>$id,'manifest_sha256'=>$p['candidate']['manifest_sha256'],'recovery_php_sha256'=>str_repeat('1',64),'slots'=>['php'=>['old'=>str_repeat('2',64),'new'=>str_repeat('3',64)]]]));
    advanceRuntime($id,'switching',['rollback_material_ready'=>true,'candidate_rechecked'=>true,'native_plan_sha256'=>hash_file('sha256',$plan)]);
}
function healthProof(string $digest):array{global $target,$schema;return ['runtime_versions'=>$target,'schema'=>$schema,'http_ready'=>true,'services_ready'=>true,'service_identity_preserved'=>true,'financial_digest'=>$digest];}
function finishedProof(string $id,array $versions):array{global $schema;return ['transaction'=>$id,'runtime_versions'=>$versions,'schema'=>$schema,'traffic_ready'=>true,'http_ready'=>true,'services_ready'=>true];}
$p=beginRuntime();$id=$p['transaction'];
check(PosRuntimeControl::status($install)['direction']==='precommit'&&file_get_contents($descriptor)===$original,'begin runtime journals inactive generation without touching descriptor');
deny(fn()=>PosApplicationPlan::prepare($install,$delivery,$schema,$now),'application preparation refuses runtime pending');
deny(fn()=>PosApplicationPlan::recheck($install,$delivery.'/catalog.json',$delivery.'/package.json',$schema,$now),'application recheck refuses runtime pending');
deny(fn()=>beginRuntime(),'pending runtime transaction blocks another');
deny(fn()=>PosRuntimeControl::commit($install,$id,$schema,$target,$now),'commit before isolated probe/health denied');
deny(fn()=>advanceRuntime($id,'maintenance_closed',['open_shifts'=>0,'web_stopped'=>true]),'cannot skip isolated probe');
deny(fn()=>advanceRuntime($id,'probe_verified',['manifest_sha256'=>$p['candidate']['manifest_sha256'],'runtime_versions'=>$target,'isolated'=>false,'http_ready'=>true]),'unisolated probe denied');
probe($id);
deny(fn()=>advanceRuntime($id,'maintenance_closed',['open_shifts'=>0,'web_stopped'=>true]),'missing actual gate denied');
openGate(str_repeat('0',32));deny(fn()=>advanceRuntime($id,'maintenance_closed',['open_shifts'=>0,'web_stopped'=>true]),'another transaction gate denied');
openGate($id);deny(fn()=>advanceRuntime($id,'maintenance_closed',['open_shifts'=>1,'web_stopped'=>true]),'open shift denied');
backup($id);
deny(fn()=>advanceRuntime($id,'switched_locked',healthProof(str_repeat('c',64))),'financial reconciliation mismatch denies runtime health');
check(PosRuntimeControl::status($install)['state']==='switching','precommit interruption classified for rollback');
$nativePlan=$install.'/control/runtime-work-'.$id.'/native-swap.json';$nativeOriginal=file_get_contents($nativePlan);put($nativePlan,'tampered');
deny(fn()=>PosRuntimeControl::status($install),'changed native swap plan fails closed even after journal transition');put($nativePlan,$nativeOriginal);
advanceRuntime($id,'rollback_pending',['reason'=>'interrupted']);
deny(fn()=>advanceRuntime($id,'rolled_back_locked',['runtime_versions'=>$target,'schema'=>$schema,'http_ready'=>true,'services_ready'=>true,'financial_digest'=>$financial]),'wrong rollback runtime rejected');
advanceRuntime($id,'rolled_back_locked',['runtime_versions'=>$rt,'schema'=>$schema,'http_ready'=>true,'services_ready'=>true,'financial_digest'=>$financial]);
check(PosRuntimeControl::abort($install,$id)['state']==='aborted'&&file_get_contents($descriptor)===$original,'precommit rollback leaves original pointer intact');
deny(fn()=>PosRuntimeControl::finish($install,$id,finishedProof($id,$rt)),'cannot release pending marker while gate closed');
unlink($gate);
check(PosRuntimeControl::finish($install,$id,finishedProof($id,$rt))['traffic_ready']&&!file_exists($install.'/control/runtime-pending.json'),'terminal rollback reopens only after explicit health proof');
$p=beginRuntime();$id=$p['transaction'];probe($id);backup($id);
advanceRuntime($id,'switched_locked',healthProof($financial));
deny(fn()=>PosRuntimeControl::commit($install,$id,$schema,$rt,$now),'old measured version cannot commit candidate');
$exe=$p['candidate']['path'].'/php/php.exe';$old=file_get_contents($exe);put($exe,'tampered');
deny(fn()=>PosRuntimeControl::commit($install,$id,$schema,$target,$now),'candidate rechecked before atomic runtime pointer');
put($exe,$old);
$committed=PosRuntimeControl::commit($install,$id,$schema,$target,$now);
$d=PosUpdateTrust::decodeCanonical(file_get_contents($descriptor));
check($committed['active']&&$d['runtime_sequence']===2&&$d['runtime_versions']['php']==='8.4.29'&&$d['manager_version']==='2.0.0'&&$d['runtime_component_proofs']['php']['manifest_sha256']===$p['candidate']['manifest_sha256'],'atomic runtime pointer preserves manager and records exact proof');
deny(fn()=>PosRuntimeControl::abort($install,$id),'committed runtime cannot roll back automatically');
// Simulate power loss after pointer switch but before final commit event publication.
$work=$install.'/control/runtime-work-'.$id;
$events=glob($work.'/??????.json');sort($events,SORT_STRING);unlink(end($events));
check(PosRuntimeControl::status($install)['direction']==='postcommit','interrupted committed pointer classified forward');
check(PosRuntimeControl::commit($install,$id,$schema,$target,$now)['state']==='committed','postcommit recovery records forward completion');
unlink($gate);
deny(fn()=>PosRuntimeControl::finish($install,$id,finishedProof($id,$rt)),'incorrect final measured runtime denied');
check(PosRuntimeControl::finish($install,$id,finishedProof($id,$target))['state']==='committed','only final healthy reopened traffic clears marker');
check(file_get_contents($install.'/data/marker')==='business unchanged'&&file_get_contents($install.'/runtime/marker')==='runtime unchanged','journal itself never edits runtime binaries or business data');

// MariaDB cold datadir probe is permitted only after the owned gate and
// verified financial/schema/grant snapshot; it cannot reuse the web order.
$rt=$target;$mariaTarget=$rt;$mariaTarget['mariadb']='11.8.9';
$mariaOut=$r.'/maria-out';mkdir($mariaOut);$mariaPkg=build($maria,$pin,$mariaOut,'2.0.3',3);
$mariaManifest=file_get_contents($mariaPkg['directory'].'/manifest.json');
$mm=PosRuntimePackage::inspect($mariaPkg['directory'].'/release.zip',$mariaPkg['directory'].'/manifest.json');
[$mc,$mp]=signed($mm,$mariaManifest,3);
$mariaDelivery=$r.'/maria-delivery';mkdir($mariaDelivery);
copy($mariaPkg['directory'].'/release.zip',$mariaDelivery.'/release.zip');copy($mariaPkg['directory'].'/manifest.json',$mariaDelivery.'/manifest.json');put($mariaDelivery.'/catalog.json',$mc);put($mariaDelivery.'/package.json',$mp);
$schemaDigest=str_repeat('d',64);$privDigest=str_repeat('e',64);
$engine=PosRuntimeControl::begin($install,$mariaDelivery,$schema,$rt,$now);$id=$engine['transaction'];
$engineProof=['manifest_sha256'=>$engine['candidate']['manifest_sha256'],'runtime_versions'=>$mariaTarget,'isolated'=>true,'http_ready'=>true,'candidate_clean_shutdown'=>true,'database_isolated'=>true,'financial_digest'=>$financial,'schema_digest'=>$schemaDigest,'privileges_digest'=>$privDigest];
deny(fn()=>advanceRuntime($id,'probe_verified',$engineProof),'MariaDB cannot assert a cold clone before maintenance and backup');
openGate($id);advanceRuntime($id,'maintenance_closed',['open_shifts'=>0,'web_stopped'=>true]);
deny(fn()=>advanceRuntime($id,'backup_verified',['verified'=>true,'backup_sha256'=>str_repeat('b',64),'financial_digest'=>$financial]),'engine backup requires logical schema and privilege proof');
advanceRuntime($id,'backup_verified',['verified'=>true,'backup_sha256'=>str_repeat('b',64),'financial_digest'=>$financial,'schema_digest'=>$schemaDigest,'privileges_digest'=>$privDigest]);
$badEngine=$engineProof;$badEngine['privileges_digest']=str_repeat('f',64);deny(fn()=>advanceRuntime($id,'probe_verified',$badEngine),'changed candidate privileges deny engine probe');
$badEngine=$engineProof;$badEngine['candidate_clean_shutdown']=false;deny(fn()=>advanceRuntime($id,'probe_verified',$badEngine),'unclean candidate shutdown denies engine probe');
advanceRuntime($id,'probe_verified',$engineProof);
$plan=$install.'/control/runtime-work-'.$id.'/native-swap.json';put($plan,can(['transaction'=>$id,'manifest_sha256'=>$engine['candidate']['manifest_sha256'],'slots'=>['binary'=>['old'=>str_repeat('4',64),'new'=>str_repeat('5',64)],'data'=>['old'=>str_repeat('6',64),'new'=>str_repeat('7',64)]]]));
advanceRuntime($id,'switching',['rollback_material_ready'=>true,'candidate_rechecked'=>true,'native_plan_sha256'=>hash_file('sha256',$plan)]);
$engineHealth=['runtime_versions'=>$mariaTarget,'schema'=>$schema,'http_ready'=>true,'services_ready'=>true,'service_identity_preserved'=>true,'financial_digest'=>$financial,'schema_digest'=>$schemaDigest,'privileges_digest'=>$privDigest];
$badHealth=$engineHealth;$badHealth['schema_digest']=str_repeat('f',64);deny(fn()=>advanceRuntime($id,'switched_locked',$badHealth),'changed switched engine schema denies commit');
advanceRuntime($id,'switched_locked',$engineHealth);
check(PosRuntimeControl::commit($install,$id,$schema,$mariaTarget,$now)['state']==='committed','engine candidate only commits after cold clone and matching logical fingerprints');
unlink($gate);
check(PosRuntimeControl::finish($install,$id,finishedProof($id,$mariaTarget))['traffic_ready'],'engine committed pointer opens only after target service proof');
// Retention is read-only and keeps the most recent successful generation of
// each component, even after the minimum 30 days. Exercise a later signed PHP
// patch with a synthetic archive and real update journal.
$oldPHP=$work;$oldPHPId=basename($oldPHP);$oldPHPId=substr($oldPHPId,strlen('runtime-work-'));
$review2=$review;$review2['php']['from']='8.4.29';$review2['php']['to']='8.4.30';
$review2['php']['vendor_source']='https://downloads.php.net/~windows/releases/archives/php-8.4.30-Win32-vs17-x64.zip';
$out3=$r.'/php-next';mkdir($out3);$new=build($review2,$pin,$out3,'2.0.4',4);
$mr=file_get_contents($new['directory'].'/manifest.json');$rt=$mariaTarget;$target=$rt;$target['php']='8.4.30';
[$catalog4,$package4]=signed(PosRuntimePackage::inspect($new['directory'].'/release.zip',$new['directory'].'/manifest.json'),$mr,4);
$delivery=$r.'/next-delivery';mkdir($delivery);copy($new['directory'].'/release.zip',$delivery.'/release.zip');copy($new['directory'].'/manifest.json',$delivery.'/manifest.json');put($delivery.'/catalog.json',$catalog4);put($delivery.'/package.json',$package4);
$p=beginRuntime();$id=$p['transaction'];
deny(fn()=>PosRuntimeControl::retentionInventory($install,$now),'retention refuses pending maintenance');
probe($id);backup($id);advanceRuntime($id,'switched_locked',healthProof($financial));PosRuntimeControl::commit($install,$id,$schema,$target,$now);unlink($gate);PosRuntimeControl::finish($install,$id,finishedProof($id,$target));
$pointerBefore=file_get_contents($descriptor);
$inventory=PosRuntimeControl::retentionInventory($install,time());
check(count($inventory['records'])===3&&!$inventory['records'][0]['eligible']&&$inventory['records'][0]['reason']==='retention_period','older generation must age before retention eligibility');
$inventory=PosRuntimeControl::retentionInventory($install,time()+31*86400);
check($inventory['records'][0]['transaction']===$oldPHPId&&$inventory['records'][0]['eligible']&&count($inventory['records'][0]['assets'])===2&&$inventory['records'][0]['backup_sha256']===str_repeat('b',64),'old PHP retention plan binds exact pre-update backup and only private assets');
check(!$inventory['records'][1]['eligible']&&!$inventory['records'][2]['eligible'],'latest MariaDB and PHP generations remain protected after aging');
deny(fn()=>PosRuntimeControl::retentionInventory($install,time(),0),'retention cannot be shortened below 30 days');
check(file_get_contents($descriptor)===$pointerBefore&&file_get_contents($install.'/data/marker')==='business unchanged','retention preview never touches descriptor or data');
$traffic=$oldPHP.'/traffic-ready.json';$proof=file_get_contents($traffic);put($traffic,'{}');
deny(fn()=>PosRuntimeControl::retentionInventory($install,time()+31*86400),'tampered reopened-health evidence denies retention');put($traffic,$proof);
echo 'Runtime control acceptance: '.($n-$baseChecks).' additional checks passed.'.PHP_EOL;
