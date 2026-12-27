<?php

declare(strict_types=1);
require_once __DIR__.'/PosFreshManagerPreflight.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    if($argc!==7)throw new RuntimeException('Usage: pos-fresh-manager-preflight.php ROOT INDEPENDENT_ROOT_SHA DOMAIN CONTEXT INDEPENDENT_CONTEXT_SHA DELIVERY');
    $result=PosFreshManagerPreflight::verify(PosUpdateTrust::read($argv[1]),$argv[2],$argv[3],PosUpdateTrust::read($argv[4],65536),$argv[5],$argv[6],time());
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){
    // No paths, hashes from supplied bytes, or manually entered data in the failure response.
    fwrite(STDERR,"Initial POS manager preflight rejected. Verify independently reviewed inputs.\n");
    exit(1);
}
