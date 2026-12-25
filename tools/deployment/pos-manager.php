<?php

declare(strict_types=1);
require_once __DIR__.'/PosManagerControl.php';
require_once __DIR__.'/PosApplicationPlan.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    $now=time();
    $r=match($argv[1]??''){
        'build'=>$argc===8&&ctype_digit($argv[5])&&ctype_digit($argv[7])?PosManagerRelease::build($argv[2],$argv[3],$argv[4],(int)$argv[5],$argv[6],(int)$argv[7]):throw new RuntimeException('build MANAGER_SOURCE VERSION COMMIT SEQUENCE OUTPUT EPOCH'),
        'inspect'=>$argc===4?PosManagerRelease::inspect($argv[2],$argv[3]):throw new RuntimeException('inspect ARCHIVE MANIFEST (not trusted)'),
        'schema'=>$argc===2?['schema_version'=>PosApplicationPlan::migrationVersion(preg_split('/\r\n|\n|\r/',trim(stream_get_contents(STDIN,65536))))]:throw new RuntimeException('schema (ledger versions on stdin)'),
        'current'=>$argc===3?PosManagerControl::current($argv[2]):throw new RuntimeException('current INSTALL_ROOT'),
        'bootstrap'=>$argc===9&&ctype_digit($argv[7])?PosManagerControl::bootstrap($argv[2],PosUpdateTrust::read($argv[3]),$argv[4],$argv[5],PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($argv[6],65536),65536),(int)$argv[7],$argv[8],$now):throw new RuntimeException('bootstrap INSTALL_ROOT ROOT_ENVELOPE INDEPENDENT_SHA DOMAIN PROTECTED_RUNTIME_CONTEXT SCHEMA DELIVERY'),
        'preview'=>$argc===7&&ctype_digit($argv[6])?PosManagerControl::preview($argv[2],$argv[3],$argv[4],$argv[5],null,(int)$argv[6],$now):throw new RuntimeException('preview INSTALL_ROOT CATALOG PACKAGE MANIFEST SCHEMA'),
        'verify'=>$argc===5&&ctype_digit($argv[4])?(static function()use($argv,$now){$b=PosApplicationPackage::bundle($argv[3]);return PosManagerControl::preview($argv[2],$argv[3].'/catalog.json',$argv[3].'/package.json',$b['manifest'],$b['archive'],(int)$argv[4],$now);})():throw new RuntimeException('verify INSTALL_ROOT DELIVERY SCHEMA'),
        'prepare'=>$argc===5&&ctype_digit($argv[4])?PosManagerControl::prepare($argv[2],$argv[3],(int)$argv[4],$now):throw new RuntimeException('prepare INSTALL_ROOT DELIVERY SCHEMA'),
        'commit'=>$argc===5&&ctype_digit($argv[4])?PosManagerControl::commit($argv[2],$argv[3],(int)$argv[4],$now):throw new RuntimeException('commit INSTALL_ROOT TRANSACTION SCHEMA'),
        'recover'=>$argc===3?PosManagerControl::recover($argv[2]):throw new RuntimeException('recover INSTALL_ROOT'),
        default=>throw new RuntimeException('Use build, inspect, schema, bootstrap, current, preview, verify, prepare, commit or recover.')
    };
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'POS maintenance manager rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid manager metadata.').PHP_EOL);exit(1);}
