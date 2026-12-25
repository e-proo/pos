<?php

declare(strict_types=1);
require __DIR__.'/PosApplicationPlan.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    $result=match($argv[1]??''){
        'schema'=> $argc===2?['schema_version'=>PosApplicationPlan::migrationVersion(preg_split('/\r\n|\r|\n/',trim(stream_get_contents(STDIN,65536))))]:throw new RuntimeException('schema: version lines on stdin'),
        'accept-catalog'=> $argc===5&&ctype_digit($argv[4])?PosApplicationPlan::acceptCatalog($argv[2],$argv[3],(int)$argv[4],time()):throw new RuntimeException('accept-catalog INSTALL_ROOT CATALOG MEASURED_SCHEMA'),
        'preview'=> $argc===6&&ctype_digit($argv[5])?PosApplicationPlan::preview($argv[2],$argv[3],$argv[4],(int)$argv[5],time()):throw new RuntimeException('preview INSTALL_ROOT CATALOG PACKAGE MEASURED_SCHEMA'),
        'preview-manifest'=> $argc===7&&ctype_digit($argv[6])?PosApplicationPlan::preview($argv[2],$argv[3],$argv[4],(int)$argv[6],time(),$argv[5]):throw new RuntimeException('preview-manifest INSTALL_ROOT CATALOG PACKAGE MANIFEST MEASURED_SCHEMA'),
        'prepare'=> $argc===5&&ctype_digit($argv[4])?PosApplicationPlan::prepare($argv[2],$argv[3],(int)$argv[4],time()):throw new RuntimeException('prepare INSTALL_ROOT DELIVERY_DIR MEASURED_SCHEMA'),
        'recheck'=> $argc===6&&ctype_digit($argv[5])?PosApplicationPlan::recheck($argv[2],$argv[3],$argv[4],(int)$argv[5],time()):throw new RuntimeException('recheck INSTALL_ROOT CURRENT_CATALOG PACKAGE MEASURED_SCHEMA'),
        default=>throw new RuntimeException('Use schema, accept-catalog, preview, preview-manifest, prepare or recheck.')
    };
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'POS application plan rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid metadata.').PHP_EOL);exit(1);}
