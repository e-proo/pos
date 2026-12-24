<?php

declare(strict_types=1);

require_once __DIR__ . '/PosUpdateTrustStore.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
ini_set('display_errors','0');

function trustOutput(string $path,string $bytes): void
{
    if (file_exists($path)||is_link($path)) throw new RuntimeException('Refusing to overwrite output.');
    $file=fopen($path,'xb');
    if($file===false) throw new RuntimeException('Cannot create output.');
    try {
        if(fwrite($file,$bytes)!==strlen($bytes)||!fflush($file)||(function_exists('fsync')&&!fsync($file))) throw new RuntimeException('Cannot persist signed output.');
    } finally { fclose($file); }
}

function trustSigningKey(string $path,array $metadata): OpenSSLAsymmetricKey
{
    $pem=PosUpdateTrust::read($path,65536);
    $pass=getenv('POS_UPDATE_SIGNING_PASSPHRASE');
    $pass=$pass===false?'':$pass;
    try {
        if(!in_array($metadata['domain']??null,['lab','beta','stable'],true)||($metadata['product']??null)!=='pos'||($metadata['format']??null)!==1||!in_array($metadata['kind']??null,['root','catalog','package'],true)) throw new RuntimeException('Unsupported POS metadata for signing.');
        if($metadata['domain']==='stable'&&(!str_starts_with($pem,'-----BEGIN ENCRYPTED PRIVATE KEY-----')||$pass==='')) throw new RuntimeException('Stable signing requires an encrypted PKCS#8 private key and its locally supplied passphrase.');
        $private=@openssl_pkey_get_private($pem,$pass);
        if($private===false) throw new RuntimeException('Cannot unlock signing key.');
        return $private;
    } finally { unset($pem,$pass); }
}

try {
    $action=$argv[1]??'';
    $now=time();
    switch($action){
        case 'key-id':
            if($argc!==3) throw new RuntimeException('Usage: key-id PUBLIC_PEM');
            $result=['key_id'=>PosUpdateTrust::publicKeyId(PosUpdateTrust::read($argv[2],8192))];
            break;
        case 'fingerprint':
            if($argc!==3) throw new RuntimeException('Usage: fingerprint ROOT_ENVELOPE');
            $result=['sha256'=>hash('sha256',PosUpdateTrust::read($argv[2])),'trusted'=>false];
            break;
        case 'sign':
            if($argc!==5) throw new RuntimeException('Usage: sign CANONICAL_PAYLOAD NEW_ENVELOPE PRIVATE_PEM');
            $metadata=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($argv[2]));
            $raw=PosUpdateTrust::sign($metadata,trustSigningKey($argv[4],$metadata));
            trustOutput($argv[3],$raw);
            $result=['signed'=>true,'sha256'=>hash('sha256',$raw)];
            break;
        case 'cosign':
            if($argc!==5) throw new RuntimeException('Usage: cosign EXISTING_ENVELOPE NEW_ENVELOPE PRIVATE_PEM');
            $previous=PosUpdateTrust::read($argv[2]);
            $metadata=PosUpdateTrust::payload($previous);
            $raw=PosUpdateTrust::sign($metadata,trustSigningKey($argv[4],$metadata),$previous);
            trustOutput($argv[3],$raw);
            $result=['signed'=>true,'sha256'=>hash('sha256',$raw)];
            break;
        case 'initialize':
            if($argc!==6) throw new RuntimeException('Usage: initialize NEW_TRUST_DIRECTORY ROOT_ENVELOPE INDEPENDENT_SHA256 DOMAIN');
            $result=PosUpdateTrustStore::initialize($argv[2],PosUpdateTrust::read($argv[3]),$argv[4],$argv[5],$now);
            break;
        case 'status':
            if($argc!==4) throw new RuntimeException('Usage: status TRUST_DIRECTORY INDEPENDENT_INITIAL_SHA256');
            $result=PosUpdateTrustStore::status($argv[2],$argv[3],$now);
            break;
        case 'rotate':
            if($argc!==5) throw new RuntimeException('Usage: rotate TRUST_DIRECTORY INDEPENDENT_INITIAL_SHA256 NEXT_ROOT_ENVELOPE');
            $result=PosUpdateTrustStore::rotate($argv[2],$argv[3],PosUpdateTrust::read($argv[4]),$now);
            break;
        case 'accept-catalog':
            if($argc!==5) throw new RuntimeException('Usage: accept-catalog TRUST_DIRECTORY INDEPENDENT_INITIAL_SHA256 CATALOG_ENVELOPE');
            $result=PosUpdateTrustStore::acceptCatalog($argv[2],$argv[3],PosUpdateTrust::read($argv[4]),$now);
            break;
        case 'verify-application':
            if($argc!==9) throw new RuntimeException('Usage: verify-application TRUST_DIRECTORY INDEPENDENT_INITIAL_SHA256 CATALOG PACKAGE PROTECTED_INSTALLED_CONTEXT ARCHIVE MANIFEST');
            $installed=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($argv[6],65536),65536);
            $result=PosUpdateTrustStore::verifyApplication($argv[2],$argv[3],PosUpdateTrust::read($argv[4]),PosUpdateTrust::read($argv[5]),$installed,$argv[7],$argv[8],$now);
            break;
        default:
            throw new RuntimeException('Use key-id, fingerprint, sign, cosign, initialize, status, rotate, accept-catalog or verify-application.');
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
} catch (Throwable $error) {
    // Explicit verifier messages contain no credentials, keys or signed input.
    fwrite(STDERR,'POS trust operation rejected: '.($error instanceof RuntimeException?$error->getMessage():'malformed or unreadable metadata.').PHP_EOL);
    exit(1);
}
