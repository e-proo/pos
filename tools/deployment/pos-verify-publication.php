<?php
declare(strict_types=1);
require __DIR__.'/PosPublisherReview.php';
require __DIR__.'/PosRuntimePublisherReview.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    if(!in_array($argc,[15,17],true))throw new RuntimeException('Publication verifier requires exact review, independent pins, outer artifact, local build and signed transport.');
    $ci=PosUpdateTrust::read($argv[1]);$decision=PosUpdateTrust::read($argv[2]);$beta=$argv[3]==='-'?null:PosUpdateTrust::read($argv[3]);
    $reviewPem=PosUpdateTrust::read($argv[4],8192);$ownerPem=PosUpdateTrust::read($argv[6],8192);$now=(int)$argv[14];
    // Unsigned kind selects only an independent verifier; it does not
    // authorize anything until exact pinned signatures are checked.
    $outer=PosUpdateTrust::decodeCanonical($ci);$record=PosUpdateTrust::decodeCanonical(base64_decode($outer['payload'],true)?:'');
    $runtime=($record['kind']??null)==='pos-runtime-ci-evidence';
    $class=$runtime?PosRuntimePublisherReview::class:PosPublisherReview::class;
    $review=$class::authorize($ci,$decision,$beta,$reviewPem,$argv[5],$ownerPem,$argv[7],$argv[8],$argv[9],$now);
    $result=$class::publication($review,PosUpdateTrust::read($argv[10]),$argv[11],PosUpdateTrust::read($argv[12]),PosUpdateTrust::read($argv[13]),$argv[9],$now);
    if($argc===17)$result=$class::expansion($review,PosUpdateTrust::read($argv[15]),$ownerPem,$argv[7],PosUpdateTrust::read($argv[10]),$argv[11],PosUpdateTrust::read($argv[16]),PosUpdateTrust::read($argv[12]),PosUpdateTrust::read($argv[13]),$argv[9],$now);
    // Proof and signing roles must be independent.
    foreach(PosUpdateTrust::payload(PosUpdateTrust::read($argv[10]))['keys'] as $publicKey)if(in_array($publicKey['id'],[$argv[5],$argv[7]],true))throw new RuntimeException('Review role overlaps signing root.');
    $result['beta']=$beta===null?null:PosPublisherReview::verify($beta,$ownerPem,$argv[7],$runtime?'pos-runtime-beta-acceptance':'pos-beta-acceptance');
    $result['beta_sha256']=$beta===null?null:hash('sha256',$beta);
    echo PosUpdateTrust::canonical($result);
}catch(Throwable $e){fwrite(STDERR,'Publication rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid publication material.').PHP_EOL);exit(1);}
