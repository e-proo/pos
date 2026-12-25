<?php

declare(strict_types=1);
require __DIR__.'/PosDatabaseLogicalFingerprint.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
try{
    if($argc!==4&&($argc!==5||$argv[4]!=='privileges'))throw new RuntimeException('Usage: pos-db-fingerprint.php CLIENT PROTECTED_OPTIONS POS_DATABASE [privileges]');
    $r=$argc===5?PosDatabaseLogicalFingerprint::privileges($argv[1],$argv[2],$argv[3]):PosDatabaseLogicalFingerprint::capture($argv[1],$argv[2],$argv[3]);
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Logical database fingerprint rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid database evidence.').PHP_EOL);exit(1);}
