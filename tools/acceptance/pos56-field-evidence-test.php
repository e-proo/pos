<?php
declare(strict_types=1);
require __DIR__.'/pos56-field-evidence.php';
$matrixFile=dirname(__DIR__,2).'/docs/POS-56-ACCEPTANCE-MATRIX.json';
$matrix=Pos56FieldEvidence::matrix($matrixFile);
$dir=sys_get_temp_dir().'/pos56-field-fixture-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$file=$dir.'/evidence.json';
$sha=str_repeat('a',40);$installer=str_repeat('b',64);$catalog=str_repeat('c',64);
$example=['format'=>1,'mode'=>'synthetic','source_commit'=>$sha,'installer_sha256'=>$installer,'catalog_sha256'=>$catalog,'checks'=>[]];
foreach($matrix as $id=>$c)$example['checks'][]=['id'=>$id,'environment'=>$c['environment'],'status'=>'pass','run_or_record_id'=>'synthetic-record','evidence_sha256'=>str_repeat('d',64),'actual'=>'Synthetic fixture only; never field proof.'];
$checks=0;
function good(bool $value,string $message):void{global $checks;if(!$value)throw new RuntimeException('FAIL '.$message);echo 'PASS '.++$checks.': '.$message.PHP_EOL;}
function deny(callable $check,string $message):void{try{$check();}catch(Throwable){good(true,$message);return;}good(false,$message);}
function evaluate(array $r):array{global $file,$matrixFile,$sha,$installer,$catalog;file_put_contents($file,json_encode($r,JSON_THROW_ON_ERROR));return Pos56FieldEvidence::validate($file,$matrixFile,$sha,$installer,$catalog);}
try{
    $s=evaluate($example);good($s['state']==='evidence_incomplete'&&!$s['commercial_release_approved']&&$s['structural_validation_only'],'even all-green synthetic input cannot pass field gate');
    $r=$example;$r['mode']='field';$s=evaluate($r);good($s['state']==='inventory_complete_for_independent_review'&&!$s['commercial_release_approved']&&$s['structural_validation_only'],'complete schema only permits independent review, never publication');
    $t=$r;array_pop($t['checks']);$s=evaluate($t);good($s['state']==='evidence_incomplete'&&$s['counts']['not_run']===1,'omitted check counted not run');
    $t=$r;$t['checks'][0]['environment']='hosted_windows';deny(fn()=>evaluate($t),'hosted runner cannot replace physical Win10');
    $t=$r;foreach($t['checks'] as &$entry)if($entry['id']==='GATEWAY-STAGING')$entry['environment']='isolated_gateway';unset($entry);deny(fn()=>evaluate($t),'local D1/R2 emulation cannot replace dedicated provider staging');
    $t=$r;foreach($t['checks'] as &$entry)if($entry['id']==='PUBLISHER-KEY-CUSTODY')$entry['environment']='hosted_windows';unset($entry);deny(fn()=>evaluate($t),'CI cannot substitute independently controlled offline signing station');
    $t=$r;$t['checks'][0]['status']='pass';$t['checks'][0]['evidence_sha256']=null;deny(fn()=>evaluate($t),'pass without artifact or record denied');
    $t=$r;$t['checks'][0]['status']='blocked';$t['checks'][0]['run_or_record_id']=null;$t['checks'][0]['evidence_sha256']=null;$t['checks'][0]['actual']='Physical machine not available';$s=evaluate($t);good($s['counts']['blocked']===1&&$s['state']==='evidence_incomplete','explicit physical blocker preserved');
    $t=$r;$t['checks'][0]['status']='fail';$s=evaluate($t);good($s['counts']['fail']===1&&$s['state']==='evidence_incomplete','failure prevents complete report');
    $t=$r;$t['checks'][]=$t['checks'][0];deny(fn()=>evaluate($t),'duplicate check denied');
    $t=$r;$t['checks'][0]['id']='UNKNOWN';deny(fn()=>evaluate($t),'unknown check denied');
    $t=$r;$t['source_commit']=str_repeat('e',40);deny(fn()=>evaluate($t),'different source commit denied');
    $t=$r;$t['installer_sha256']=str_repeat('e',64);deny(fn()=>evaluate($t),'different installer bytes denied');
    $t=$r;$t['catalog_sha256']=str_repeat('e',64);deny(fn()=>evaluate($t),'different catalog denied');
    $t=$r;$t['checks'][0]['actual']='';deny(fn()=>evaluate($t),'empty actual result denied');
    $t=$r;$t['checks'][0]['raw_log']='not allowed';deny(fn()=>evaluate($t),'unexpected raw evidence fields rejected');
    $t=$r;$t['checks'][0]['status']='not_run';deny(fn()=>evaluate($t),'not-run check cannot masquerade as executed evidence');
    $t=$r;$t['checks'][0]['run_or_record_id']='https://external.example/token';deny(fn()=>evaluate($t),'arbitrary URL or credential field not accepted as record ID');
    evaluate($example);
    $command=[getenv('POS_TEST_PHP')?:PHP_BINARY,__DIR__.'/pos56-field-evidence.php',$file,$sha,$installer,$catalog];
    $proc=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('Cannot run evidence CLI.');
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);
    $v=json_decode($output,true);
    good($code===2&&is_array($v)&&$v['state']==='evidence_incomplete'&&!$v['commercial_release_approved'],'actual CLI returns distinct incomplete exit and never authorizes publication');
    echo "POS56 evidence contract: $checks checks passed.\n";
}finally{if(is_file($file))unlink($file);rmdir($dir);}
