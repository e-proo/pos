<?php

declare(strict_types=1);

require_once __DIR__ . '/PosUpdateTrust.php';

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
ini_set('display_errors','0');
umask(0077);

function keyWrite(string $path,string $bytes): void
{
    if (file_exists($path)||is_link($path)) throw new RuntimeException('Existing key output is never overwritten.');
    $stream=fopen($path,'xb');
    if ($stream===false) throw new RuntimeException('Cannot create protected key file.');
    try {
        if (PHP_OS_FAMILY!=='Windows'&&!chmod($path,0600)) throw new RuntimeException('Cannot protect key file.');
        if(fwrite($stream,$bytes)!==strlen($bytes)||!fflush($stream)||(function_exists('fsync')&&!fsync($stream))) throw new RuntimeException('Cannot persist key.');
    } finally { fclose($stream); }
}

function verifyPair(string $privatePem,string $publicPem,string $passphrase): string
{
    if (!str_starts_with($privatePem,'-----BEGIN ENCRYPTED PRIVATE KEY-----')) throw new RuntimeException('Private key must be encrypted PKCS#8.');
    $key=@openssl_pkey_get_private($privatePem,$passphrase);
    if ($key===false) throw new RuntimeException('The encrypted key could not be unlocked.');
    $details=openssl_pkey_get_details($key);
    if (!is_array($details)) throw new RuntimeException('Cannot inspect private key.');
    $id=PosUpdateTrust::publicKeyId($publicPem);
    if(!hash_equals($id,PosUpdateTrust::publicKeyId($details['key']))) throw new RuntimeException('Public and private keys do not match.');
    $challenge=random_bytes(32);
    if(!openssl_sign($challenge,$signature,$key,OPENSSL_ALGO_SHA256)||openssl_verify($challenge,$signature,openssl_pkey_get_public($publicPem),OPENSSL_ALGO_SHA256)!==1) throw new RuntimeException('Key verification challenge failed.');
    return $id;
}
$pass='';
try {
    $action=$argv[1]??'';
    if(($action==='generate'&&$argc!==4)||($action==='verify'&&$argc!==3)||!in_array($action,['generate','verify'],true)) throw new RuntimeException('Usage: generate PROTECTED_EMPTY_DIRECTORY 3072|4096, or verify PROTECTED_KEY_DIRECTORY. Passphrase is read only from stdin.');
    $input=$argv[2];
    if(!is_dir($input)||is_link($input)||($dir=realpath($input))===false) throw new RuntimeException('A protected existing directory is required.');
    if(PHP_OS_FAMILY==='Windows') {
        // A misuse guard, not a security boundary: Windows wrapper sets and
        // checks directory ACLs. PHP chmod alone cannot secure Windows PEMs.
        if(getenv('POS_UPDATE_KEY_WIN_ACL_VERIFIED')!=='1') throw new RuntimeException('Use the Windows publisher-key wrapper with protected ACLs.');
    } elseif((fileperms($dir)&0077)!==0) throw new RuntimeException('Directory must be accessible only to its owner (mode 0700).');
    // Read exactly a bounded UTF-8 passphrase and its confirmation over stdin.
    // Never read it from arguments, environment, or a persistent temp file.
    $first=fgets(STDIN,130);$second=fgets(STDIN,130);
    if(!is_string($first)||!is_string($second)||!str_ends_with($first,"\n")||!str_ends_with($second,"\n")) throw new RuntimeException('Expected two complete passphrase lines.');
    $pass=rtrim($first,"\r\n");$confirm=rtrim($second,"\r\n");unset($first,$second);
    if(strlen($pass)<16||strlen($pass)>128||preg_match('/[\x00-\x1f\x7f]/',$pass)||!hash_equals($pass,$confirm)) throw new RuntimeException('Passphrase confirmation failed or length outside 16–128 bytes.');
    unset($confirm);
    if($action==='generate'){
        if(array_values(array_diff(scandir($dir),['.','..']))!==[]) throw new RuntimeException('Use a new, empty protected key directory.');
        $bits=match($argv[3]){'3072'=>3072,'4096'=>4096,default=>throw new RuntimeException('Supported key sizes: 3072 or 4096.')};
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>$bits]);
        if(!$key||!openssl_pkey_export($key,$encrypted,$pass,['encrypt_key_cipher'=>OPENSSL_CIPHER_AES_256_CBC])) throw new RuntimeException('Encrypted RSA key generation failed.');
        $details=openssl_pkey_get_details($key);
        if(!is_array($details)) throw new RuntimeException('Cannot inspect generated key.');
        $public=$details['key'];$id=verifyPair($encrypted,$public,$pass);
        keyWrite($dir.'/private.pem',$encrypted);
        keyWrite($dir.'/public.pem',$public);
        keyWrite($dir.'/key-id.txt',$id.PHP_EOL);
        unset($encrypted,$key);
    }else{
        foreach(['private.pem','public.pem','key-id.txt'] as $file){
            $path=$dir.'/'.$file;
            if(!is_file($path)||is_link($path)||(PHP_OS_FAMILY!=='Windows'&&(fileperms($path)&0077)!==0)) throw new RuntimeException('Unsafe key file permissions or path.');
        }
        $id=verifyPair(PosUpdateTrust::read($dir.'/private.pem',65536),PosUpdateTrust::read($dir.'/public.pem',8192),$pass);
        if(!hash_equals($id,trim(PosUpdateTrust::read($dir.'/key-id.txt',256)))) throw new RuntimeException('Key fingerprint record changed.');
    }
    echo json_encode(['state'=>$action==='generate'?'encrypted_pair_created_and_verified':'encrypted_pair_verified','public_key_id'=>$id,'private_key_printed'=>false],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $error){
    fwrite(STDERR,'POS signing key operation rejected: '.($error instanceof RuntimeException?$error->getMessage():'invalid key input.').PHP_EOL);
    exit(1);
}finally{if(function_exists('sodium_memzero'))sodium_memzero($pass);else $pass='';}
