<?php

declare(strict_types=1);
require __DIR__.'/PosVcRuntimeControl.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
try{
    $json=static fn(string $p):array=>PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($p));
    $now=time();
    $r=match($argv[1]??''){
        'preview'=>$argc===6&&ctype_digit($argv[4])?PosVcRuntimeControl::preview($argv[2],$argv[3],(int)$argv[4],$json($argv[5]),$now):throw new RuntimeException('preview ROOT DELIVERY SCHEMA MEASURED'),
        'preview-metadata'=>$argc===8&&ctype_digit($argv[6])?PosVcRuntimeControl::previewMetadata($argv[2],PosUpdateTrust::read($argv[3]),PosUpdateTrust::read($argv[4]),$argv[5],(int)$argv[6],$json($argv[7]),$now):throw new RuntimeException('preview-metadata ROOT CATALOG PACKAGE MANIFEST SCHEMA MEASURED'),
        'begin'=>$argc===7&&ctype_digit($argv[4])?PosVcRuntimeControl::begin($argv[2],$argv[3],(int)$argv[4],$json($argv[5]),$argv[6],$now):throw new RuntimeException('begin ROOT DELIVERY SCHEMA MEASURED BOOT_ID'),
        'status'=>$argc===3?PosVcRuntimeControl::status($argv[2],$now):throw new RuntimeException('status ROOT'),
        'installing'=>$argc===5?PosVcRuntimeControl::installing($argv[2],$argv[3],$argv[4],$now):throw new RuntimeException('installing ROOT TX BOOT_ID'),
        'restart'=>$argc===6&&ctype_digit($argv[4])?PosVcRuntimeControl::restartRequired($argv[2],$argv[3],(int)$argv[4],$argv[5]):throw new RuntimeException('restart ROOT TX EXIT BOOT_ID'),
        'installed'=>$argc===6&&ctype_digit($argv[4])?PosVcRuntimeControl::installCompleted($argv[2],$argv[3],(int)$argv[4],$argv[5]):throw new RuntimeException('installed ROOT TX EXIT BOOT_ID'),
        'complete'=>$argc===8&&in_array($argv[6],['0','1'],true)&&in_array($argv[7],['0','1'],true)?PosVcRuntimeControl::complete($argv[2],$argv[3],$json($argv[4]),$argv[5],$argv[6]==='1',$argv[7]==='1',$now):throw new RuntimeException('complete ROOT TX MEASURED BOOT_ID DLL_READY SERVICE_HEALTH'),
        default=>throw new RuntimeException('Internal VC runtime transaction command.')
    };
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'VC runtime transaction rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid state.').PHP_EOL);exit(1);}
