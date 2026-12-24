<?php

declare(strict_types=1);
require __DIR__.'/PosLanCertificate.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    $args=array_slice($argv,2);
    $command=$argv[1]??'';
    $password=in_array($command,['create-ca','sign'],true)?rtrim(stream_get_contents(STDIN,1024)?:'',"\r\n"):'';
    $result=match($command){
        'create-ca'=>count($args)===2?PosLanCertificate::createCa($args[0],$args[1],$password):throw new InvalidArgumentException('create-ca PRIVATE_OFFLINE_DIRECTORY STORE_ID (password on stdin)'),
        'request'=>count($args)===3?PosLanCertificate::request(...$args):throw new InvalidArgumentException('request NEW_PRIVATE_SERVER_DIRECTORY STORE_ID PRIVATE_IPV4'),
        'sign'=>count($args)===5?PosLanCertificate::sign(...array_merge($args,[$password])):throw new InvalidArgumentException('sign OFFLINE_CA_DIRECTORY CSR STORE_ID PRIVATE_IPV4 OUTPUT_CERTIFICATE (password on stdin)'),
        'verify'=>count($args)===5?PosLanCertificate::verify(...$args):throw new InvalidArgumentException('verify CA_PEM LEAF_PEM KEY_PEM PRIVATE_IPV4 EXPECTED_CA_SHA256'),
        default=>throw new InvalidArgumentException('Commands: create-ca, request, sign, verify'),
    };
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR,'POS TLS: '.$e->getMessage().PHP_EOL); exit(1); }
