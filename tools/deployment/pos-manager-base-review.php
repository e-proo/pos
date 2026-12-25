<?php

declare(strict_types=1);
require __DIR__.'/PosManagerBaseReview.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    if($argc!==14||!ctype_digit($argv[13]))throw new RuntimeException('Usage: pos-manager-base-review.php BASE_DELIVERY ROOT ROOT_PIN DOMAIN BASE_CI BASE_OWNER REVIEW_PUBLIC REVIEW_PIN OWNER_PUBLIC OWNER_PIN CANDIDATE_COMMIT CANDIDATE_VERSION CANDIDATE_SEQUENCE');
    $r=PosManagerBaseReview::verify($argv[1],PosUpdateTrust::read($argv[2]),$argv[3],$argv[4],PosUpdateTrust::read($argv[5]),PosUpdateTrust::read($argv[6]),PosUpdateTrust::read($argv[7],8192),$argv[8],PosUpdateTrust::read($argv[9],8192),$argv[10],$argv[11],$argv[12],(int)$argv[13],time());
    echo PosUpdateTrust::canonical($r).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Manager baseline rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid baseline material.').PHP_EOL);exit(1);}
