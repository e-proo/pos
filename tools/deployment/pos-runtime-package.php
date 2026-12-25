<?php

declare(strict_types=1);
require_once __DIR__.'/PosRuntimePlan.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    $now=time();
    $measure=static fn(string $p):array=>PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($p,65536),65536);
    $r=match($argv[1]??''){
        'build'=>$argc===10&&ctype_digit($argv[7])&&ctype_digit($argv[9])?PosRuntimePackage::build($argv[2],$argv[3],$measure($argv[4]),$argv[5],$argv[6],(int)$argv[7],$argv[8],(int)$argv[9]):throw new RuntimeException('build VENDOR_TREE MANIFEST_SHA REVIEW_JSON VERSION COMMIT SEQUENCE OUTPUT EPOCH'),
        'inspect'=>$argc===4?PosRuntimePackage::inspect($argv[2],$argv[3]):throw new RuntimeException('inspect ARCHIVE MANIFEST (unsigned/untrusted)'),
        'prepare'=>$argc===6&&ctype_digit($argv[4])?PosRuntimePlan::prepare($argv[2],$argv[3],(int)$argv[4],$measure($argv[5]),$now):throw new RuntimeException('prepare INSTALL_ROOT DELIVERY SCHEMA MEASURED_RUNTIME_JSON'),
        'recheck'=>$argc===7&&ctype_digit($argv[5])?PosRuntimePlan::recheck($argv[2],$argv[3],$argv[4],(int)$argv[5],$measure($argv[6]),$now):throw new RuntimeException('recheck INSTALL_ROOT CATALOG PACKAGE SCHEMA MEASURED_RUNTIME_JSON'),
        'preview'=>$argc===8&&ctype_digit($argv[6])?PosRuntimePlan::preview($argv[2],$argv[3],$argv[4],$argv[5],(int)$argv[6],$measure($argv[7]),$now):throw new RuntimeException('preview INSTALL_ROOT CATALOG PACKAGE MANIFEST SCHEMA MEASURED_RUNTIME_JSON'),
        default=>throw new RuntimeException('Use build, inspect, preview, prepare or recheck. No activation command.')
    };
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'POS runtime package rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid runtime material.').PHP_EOL);exit(1);}
