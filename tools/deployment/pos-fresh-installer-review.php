<?php

declare(strict_types=1);
require_once __DIR__.'/PosFreshInstallerReview.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    if($argc!==10)throw new RuntimeException('Distribution, release, runtime/publisher/root/context pins and manager delivery required.');
    $r=PosFreshInstallerReview::verify(...[...array_slice($argv,1),time()]);
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,"POS fresh installer input review rejected. Check independently reviewed artifacts and compatibility.\n");exit(1);}
