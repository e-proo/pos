<?php

declare(strict_types=1);
require_once __DIR__.'/PosRuntimeControl.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    // Internal CLI: only the native protected manager adapter may call this
    // after proving the specific OS operation. No web route or user-supplied command.
    $json=static fn(string $path):array=>PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($path,1048576));
    $now=time();
    $r=match($argv[1]??''){
        'begin'=>$argc===6&&ctype_digit($argv[4])?PosRuntimeControl::begin($argv[2],$argv[3],(int)$argv[4],$json($argv[5]),$now):throw new RuntimeException('begin INSTALL_ROOT DELIVERY SCHEMA MEASURED_RUNTIME_JSON'),
        'retention'=>($argc===3||$argc===4&&ctype_digit($argv[3]))?PosRuntimeControl::retentionInventory($argv[2],$now,$argc===4?(int)$argv[3]:30):throw new RuntimeException('retention INSTALL_ROOT [DAYS]'),
        'status'=>$argc===3?PosRuntimeControl::status($argv[2]):throw new RuntimeException('status INSTALL_ROOT'),
        'advance'=>$argc===6?PosRuntimeControl::advance($argv[2],$argv[3],$argv[4],$json($argv[5])):throw new RuntimeException('advance INSTALL_ROOT TRANSACTION PHASE PROTECTED_EVIDENCE_JSON'),
        'commit'=>$argc===6&&ctype_digit($argv[4])?PosRuntimeControl::commit($argv[2],$argv[3],(int)$argv[4],$json($argv[5]),$now):throw new RuntimeException('commit INSTALL_ROOT TRANSACTION SCHEMA MEASURED_RUNTIME_JSON'),
        'abort'=>$argc===4?PosRuntimeControl::abort($argv[2],$argv[3]):throw new RuntimeException('abort INSTALL_ROOT TRANSACTION'),
        'finish'=>$argc===5?PosRuntimeControl::finish($argv[2],$argv[3],$json($argv[4])):throw new RuntimeException('finish INSTALL_ROOT TRANSACTION PROTECTED_HEALTH_JSON'),
        default=>throw new RuntimeException('Internal runtime transaction command only.')
    };
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'POS runtime transaction rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid runtime state.').PHP_EOL);exit(1);}
