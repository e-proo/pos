<?php
declare(strict_types=1);
require __DIR__.'/PosPublisherReview.php';
require __DIR__.'/PosRuntimePublisherReview.php';
require __DIR__.'/PosManagerPublisherReview.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    if(!in_array($argc,[15,17,19],true))throw new RuntimeException('Publication verifier requires exact review, independent pins, outer artifact, local build and signed transport.');
    $ci=PosUpdateTrust::read($argv[1]);$decision=PosUpdateTrust::read($argv[2]);$beta=$argv[3]==='-'?null:PosUpdateTrust::read($argv[3]);
    $reviewPem=PosUpdateTrust::read($argv[4],8192);$ownerPem=PosUpdateTrust::read($argv[6],8192);$now=(int)$argv[14];
    // Unsigned kind selects only an independent verifier; it does not
    // authorize anything until exact pinned signatures are checked.
    $outer=PosUpdateTrust::decodeCanonical($ci);$record=PosUpdateTrust::decodeCanonical(base64_decode($outer['payload'],true)?:'');
    $role=match($record['kind']??null){'pos-runtime-ci-evidence'=>'runtime','pos-manager-ci-evidence'=>'manager','pos-ci-evidence'=>'application',default=>throw new RuntimeException('Unknown review role.')};
    // An isolated authority may verify one entry of a complete aggregate;
    // it must independently verify all entries and reconcile the ordered
    // inventory before atomically sealing or publishing any of them.
    $count=$argc===19?filter_var($argv[17],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>16]]):1;
    $priorCount=$argc===19?filter_var($argv[18],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>16]]):1;
    if($count===false||$priorCount===false)throw new RuntimeException('Invalid exact catalog count.');
    $class=match($role){'runtime'=>PosRuntimePublisherReview::class,'manager'=>PosManagerPublisherReview::class,'application'=>PosPublisherReview::class};
    $review=$class::authorize($ci,$decision,$beta,$reviewPem,$argv[5],$ownerPem,$argv[7],$argv[8],$argv[9],$now);
    $result=$class::publication($review,PosUpdateTrust::read($argv[10]),$argv[11],PosUpdateTrust::read($argv[12]),PosUpdateTrust::read($argv[13]),$argv[9],$now,$count);
    if($argc===17||($argc===19&&$argv[15]!=='-'))$result=$class::expansion($review,PosUpdateTrust::read($argv[15]),$ownerPem,$argv[7],PosUpdateTrust::read($argv[10]),$argv[11],PosUpdateTrust::read($argv[16]),PosUpdateTrust::read($argv[12]),PosUpdateTrust::read($argv[13]),$argv[9],$now,$count,$priorCount);
    // Proof and signing roles must be independent.
    foreach(PosUpdateTrust::payload(PosUpdateTrust::read($argv[10]))['keys'] as $publicKey)if(in_array($publicKey['id'],[$argv[5],$argv[7]],true))throw new RuntimeException('Review role overlaps signing root.');
    $result['beta']=$beta===null?null:PosPublisherReview::verify($beta,$ownerPem,$argv[7],match($role){'runtime'=>'pos-runtime-beta-acceptance','manager'=>'pos-manager-beta-acceptance','application'=>'pos-beta-acceptance'});
    $result['beta_sha256']=$beta===null?null:hash('sha256',$beta);
    echo PosUpdateTrust::canonical($result);
}catch(Throwable $e){fwrite(STDERR,'Publication rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid publication material.').PHP_EOL);exit(1);}
