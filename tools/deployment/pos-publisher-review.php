<?php

declare(strict_types=1);

require __DIR__.'/PosPublisherReview.php';
require __DIR__.'/PosRuntimePublisherReview.php';
require __DIR__.'/PosManagerPublisherReview.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
try{
    switch($argv[1]??''){
        case 'sign-review':
            if($argc!==4)throw new RuntimeException('sign-review CANONICAL_RECORD ENCRYPTED_PRIVATE_KEY (passphrase on stdin)');
            $pem=PosUpdateTrust::read($argv[3],65536);
            if(!str_starts_with($pem,'-----BEGIN ENCRYPTED PRIVATE KEY-----'))throw new RuntimeException('Encrypted PKCS#8 review key required.');
            $pass=rtrim(stream_get_contents(STDIN,16384),"\r\n");
            try{$key=openssl_pkey_get_private($pem,$pass);if($key===false)throw new RuntimeException('Cannot unlock review key.');}
            finally{if(function_exists('sodium_memzero')&&$pass!=='')sodium_memzero($pass);unset($pass,$pem);}
            echo PosPublisherReview::sign(PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($argv[2])),$key);
            break;
        case 'authorize-manager':
        case 'authorize-runtime':
        case 'authorize':
            if($argc!==11)throw new RuntimeException('authorize CI_ENVELOPE OWNER_DECISION BETA_ACCEPTANCE_OR_DASH REVIEW_PUBLIC REVIEW_PIN OWNER_PUBLIC OWNER_PIN CI_ARTIFACT_ZIP BUILD_FOLDER');
            $class=match($argv[1]){'authorize-runtime'=>PosRuntimePublisherReview::class,'authorize-manager'=>PosManagerPublisherReview::class,default=>PosPublisherReview::class};
            $result=$class::authorize(PosUpdateTrust::read($argv[2]),PosUpdateTrust::read($argv[3]),$argv[4]==='-'?null:PosUpdateTrust::read($argv[4]),PosUpdateTrust::read($argv[5],8192),$argv[6],PosUpdateTrust::read($argv[7],8192),$argv[8],$argv[9],$argv[10],time());
            echo PosUpdateTrust::canonical($result);
            break;
        default:throw new RuntimeException('Use sign-review, authorize, authorize-runtime or authorize-manager. No publication command.');
    }
}catch(Throwable $error){fwrite(STDERR,'Publisher review rejected: '.($error instanceof RuntimeException?$error->getMessage():'invalid review material.').PHP_EOL);exit(1);}
