<?php

declare(strict_types=1);
require __DIR__.'/PosMariaRuntimeConfiguration.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
try{
    if($argc!==4||!ctype_digit($argv[3]))throw new RuntimeException('Usage: pos-maria-runtime-config.php INSTALL_ROOT TRANSACTION PROBE_PORT');
    echo json_encode(PosMariaRuntimeConfiguration::stage($argv[1],$argv[2],(int)$argv[3]),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Isolated MariaDB configuration rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid configuration.').PHP_EOL);exit(1);}
