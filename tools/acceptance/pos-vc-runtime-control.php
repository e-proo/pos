<?php

declare(strict_types=1);
require __DIR__.'/pos-runtime-package.php';
require dirname(__DIR__).'/deployment/PosVcRuntimeControl.php';
$before=$n;$boot=str_repeat('a',64);$newBoot=str_repeat('b',64);
$vcOut=$r.'/vc-control-out';mkdir($vcOut);
function vcDelivery(array $review,string $pin,string $ver,int $seq,int $cat,string $out):string{
    global $r;
    $built=build($review,$pin,$out,$ver,$seq);$m=PosRuntimePackage::inspect($built['directory'].'/release.zip',$built['directory'].'/manifest.json');
    [$catalog,$pkg]=signed($m,file_get_contents($built['directory'].'/manifest.json'),$cat);
    $f=$r.'/vc-delivery-'.$seq;mkdir($f);copy($built['directory'].'/release.zip',$f.'/release.zip');copy($built['directory'].'/manifest.json',$f.'/manifest.json');put($f.'/catalog.json',$catalog);put($f.'/package.json',$pkg);
    return $f;
}
$delivery=vcDelivery($vc,$pin,'2.0.3',3,4,$vcOut);
$wrong=$rt;$wrong['php']='8.4.27';
deny(fn()=>PosVcRuntimeControl::begin($install,$delivery,$schema,$wrong,$boot,$now),'VC path refuses drift of unrelated PHP runtime');
$observed=$rt;$observed['vc']=null;$descriptor=$install.'/control/update-trust.json';$original=file_get_contents($descriptor);
$p=PosVcRuntimeControl::begin($install,$delivery,$schema,$observed,$boot,$now);$id=$p['transaction'];
check($p['state']==='vc_prepared'&&file_get_contents($descriptor)===$original&&!file_exists($install.'/config/apache/update-block.flag'),'VC preparation does not stop store services or advance committed pointer');
deny(fn()=>PosApplicationPlan::prepare($install,$delivery,$schema,$now),'other maintenance blocked by shared prerequisite transaction');
$c=PosVcRuntimeControl::installing($install,$id,$boot,$now);
check($c['state']==='installing'&&$c['candidate']['components']['vc']['to']==='14.52.37025.0','vendor intent persisted before launching prerequisite');
$observed['vc']='14.52.37025.0';
deny(fn()=>PosVcRuntimeControl::complete($install,$id,$observed,$boot,true,true,$now),'interrupted installer without completion or reboot cannot commit');
PosVcRuntimeControl::restartRequired($install,$id,3010,$boot);
check(PosVcRuntimeControl::status($install,$now)['state']==='restart_required'&&file_get_contents($descriptor)===$original,'restart required is durable, original pointer retained');
deny(fn()=>PosVcRuntimeControl::complete($install,$id,$observed,$boot,true,true,$now),'same boot cannot complete restart-required installer');
deny(fn()=>PosVcRuntimeControl::complete($install,$id,$observed,$newBoot,false,true,$now),'DLL compatibility evidence mandatory');
$old=$observed;$old['vc']='14.51.0.0';
deny(fn()=>PosVcRuntimeControl::complete($install,$id,$old,$newBoot,true,true,$now),'measured version below target refused');
$result=PosVcRuntimeControl::complete($install,$id,$observed,$newBoot,true,true,$now);
$d=PosUpdateTrust::decodeCanonical(file_get_contents($descriptor));
check($result['active']&&$d['runtime_sequence']===3&&$d['runtime_versions']['vc']==='14.52.37025.0'&&$d['manager_sequence']===2&&!file_exists($install.'/control/runtime-pending.json'),'rebooted compatible VC atomically commits without changing app/manager');
// Already newer than the next explicitly approved minimum: skip installer.
$rt=$observed;$next=$vc;$next['vc']['from']=$rt['vc'];$next['vc']['to']='14.53.0.0';
$delivery=vcDelivery($next,$pin,'2.0.4',4,5,$vcOut);
$actual=$rt;$actual['vc']='14.54.1.0';
$p=PosVcRuntimeControl::begin($install,$delivery,$schema,$actual,$newBoot,$now);
$skipped=PosVcRuntimeControl::complete($install,$p['transaction'],$actual,$newBoot,true,true,$now);
$d=PosUpdateTrust::decodeCanonical(file_get_contents($descriptor));
check($skipped['version']==='14.54.1.0'&&$d['runtime_versions']['vc']==='14.54.1.0'&&$d['runtime_sequence']===4&&!$skipped['shared_downgrade'],'newer compatible shared runtime is preserved and recorded without executing older payload');

$rt=$actual;$next['vc']['from']=$rt['vc'];$next['vc']['to']='14.55.0.0';
$delivery=vcDelivery($next,$pin,'2.0.5',5,6,$vcOut);
$previewBefore=file_get_contents($descriptor);
$offer=PosVcRuntimeControl::preview($install,$delivery,$schema,$rt,$now);
$metadata=$r.'/metadata-only-vc';mkdir($metadata);copy($delivery.'/manifest.json',$metadata.'/manifest.json');
$metadataOnly=PosVcRuntimeControl::previewMetadata($install,file_get_contents($delivery.'/catalog.json'),file_get_contents($delivery.'/package.json'),$metadata.'/manifest.json',$schema,$rt,$now);
check($metadataOnly['id']===$offer['id']&&$metadataOnly['sequence']===$offer['sequence']&&$metadataOnly['archive_bytes']===$offer['archive_bytes']&&!file_exists($metadata.'/release.zip')&&file_get_contents($descriptor)===$previewBefore,'signed VC metadata is previewable before archive transfer without observation or maintenance');

check($offer['active']===false&&$offer['required']==='14.55.0.0'&&file_get_contents($descriptor)===$previewBefore,'VC signed preview is read-only before installer execution');
$p=PosVcRuntimeControl::begin($install,$delivery,$schema,$rt,$newBoot,$now);$id=$p['transaction'];
PosVcRuntimeControl::installing($install,$id,$newBoot,$now);
PosVcRuntimeControl::installCompleted($install,$id,0,$newBoot);$actual=$rt;$actual['vc']='14.55.0.0';
check(PosVcRuntimeControl::complete($install,$id,$actual,$newBoot,true,true,$now)['state']==='committed','successful vendor completion with verified DLLs does not require unnecessary reboot');
echo 'VC prerequisite transaction acceptance: '.($n-$before).' additional checks passed.'.PHP_EOL;
