<?php

declare(strict_types=1);

require_once __DIR__.'/PosApplicationPackage.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');

try {
    $action=$argv[1]??'';
    switch($action){
        case 'build':
            if($argc!==8||!ctype_digit($argv[5])||!ctype_digit($argv[7]))throw new RuntimeException('Usage: build COMPILED_SOURCE VERSION COMMIT SEQUENCE OUTPUT SOURCE_DATE_EPOCH');
            $r=PosApplicationPackage::build($argv[2],$argv[3],$argv[4],(int)$argv[5],$argv[6],(int)$argv[7]);break;
        case 'compose':
            if($argc!==4)throw new RuntimeException('Usage: compose BUILD_FOLDER CANONICAL_APPROVAL_RECORD');
            echo PosUpdateTrust::canonical(PosApplicationPackage::compose($argv[2],$argv[3]));exit(0);
        case 'catalog-entry':
            if($argc!==3)throw new RuntimeException('Usage: catalog-entry PACKAGE_ENVELOPE');
            echo PosUpdateTrust::canonical(PosApplicationPackage::catalogEntry(PosUpdateTrust::read($argv[2])));exit(0);
        case 'inspect':
            if($argc!==3)throw new RuntimeException('Usage: inspect DELIVERY_FOLDER');
            $r=PosApplicationPackage::inspect($argv[2]);break;
        case 'verify':
        case 'stage':
            if($argc!==($action==='stage'?7:6))throw new RuntimeException('Usage: verify/stage TRUST_DIRECTORY INDEPENDENT_ROOT_SHA256 PROTECTED_INSTALLED_CONTEXT DELIVERY_FOLDER [PROTECTED_STAGING_DIRECTORY]');
            $context=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($argv[4],65536),65536);
            $b=PosApplicationPackage::bundle($argv[5]);
            $r=PosUpdateTrustStore::prepareApplication($argv[2],$argv[3],$b['catalog'],$b['package'],$context,$b['archive'],$b['manifest'],$action==='stage'?$argv[6]:null,time());break;
        case 'recheck':
            if($argc!==8)throw new RuntimeException('Usage: recheck TRUST_DIRECTORY INDEPENDENT_ROOT_SHA256 PROTECTED_INSTALLED_CONTEXT CURRENT_CATALOG PACKAGE_ENVELOPE PROTECTED_STAGING_DIRECTORY');
            $context=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($argv[4],65536),65536);
            $r=PosUpdateTrustStore::recheckApplication($argv[2],$argv[3],PosUpdateTrust::read($argv[5]),PosUpdateTrust::read($argv[6]),$context,$argv[7],time());break;
        default:throw new RuntimeException('Use build, compose, catalog-entry, inspect, verify, stage or recheck.');
    }
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){
    fwrite(STDERR,'POS application package rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid metadata or payload.').PHP_EOL);
    exit(1);
}
