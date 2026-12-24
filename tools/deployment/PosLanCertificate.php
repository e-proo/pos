<?php

declare(strict_types=1);

/** Shop-specific offline CA and CSR workflow. A cashier never receives the CA's private key. */
final class PosLanCertificate
{
    private static function fail(string $message): never { throw new RuntimeException($message); }

    public static function privateIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return false;
        $a = array_map('intval', explode('.', $ip));
        return $a[0] === 10 || ($a[0] === 172 && $a[1] >= 16 && $a[1] <= 31) || ($a[0] === 192 && $a[1] === 168);
    }

    private static function store(string $store): void
    {
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{1,39}\z/D', $store)) self::fail('Use a short distinct shop identifier.');
    }

    private static function config(?string $ip, callable $callback): mixed
    {
        if ($ip !== null && !self::privateIp($ip)) self::fail('Only an RFC1918 private IPv4 address may be certified for POS.');
        $temp = tempnam(sys_get_temp_dir(), 'pos-tls-');
        if ($temp === false) self::fail('Cannot create TLS configuration.');
        $san = $ip === null ? '' : "subjectAltName=IP:$ip,IP:127.0.0.1\n";
        $config = <<<CONF
[ req ]
distinguished_name=dn
prompt=no
default_md=sha256
[ dn ]
CN=POS
[ v3_ca ]
basicConstraints=critical,CA:TRUE,pathlen:0
keyUsage=critical,keyCertSign,cRLSign
subjectKeyIdentifier=hash
authorityKeyIdentifier=keyid:always
[ v3_server ]
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectKeyIdentifier=hash
authorityKeyIdentifier=keyid,issuer
$san
CONF;
        try {
            if (file_put_contents($temp, $config) !== strlen($config)) self::fail('Cannot write TLS configuration.');
            return $callback($temp);
        } finally { @unlink($temp); }
    }

    private static function pem(string $path): string
    {
        if (!is_file($path) || is_link($path) || filesize($path) < 1 || filesize($path) > 65536) self::fail('Missing or invalid certificate material.');
        $data = file_get_contents($path);
        if ($data === false) self::fail('Cannot read certificate material.');
        return $data;
    }

    private static function write(string $path, string $data, bool $private = false): void
    {
        $f = @fopen($path, 'xb');
        if (!$f) self::fail('Refusing to overwrite certificate material.');
        try {
            if ($private && PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) self::fail('Cannot protect private key.');
            if (fwrite($f, $data) !== strlen($data) || !fflush($f)) self::fail('Cannot persist certificate material.');
        } finally { fclose($f); }
    }

    private static function directory(string $directory): string
    {
        if (file_exists($directory) || is_link($directory) || !is_dir(dirname($directory)) || !mkdir($directory, 0700)) self::fail('A new protected certificate directory is required.');
        return realpath($directory) ?: self::fail('Certificate directory unavailable.');
    }

    private static function rsa(string $config): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['config'=>$config,'private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        return $key ?: self::fail('RSA key generation failed.');
    }

    private static function passphrase(string $password): void
    {
        if (strlen($password) < 16 || strlen($password) > 256 || preg_match('/[\x00-\x1f\x7f]/', $password)) self::fail('Offline CA password must be at least 16 bytes, without control characters.');
    }

    public static function createCa(string $directory, string $store, string $password): array
    {
        self::store($store); self::passphrase($password);
        $directory = self::directory($directory);
        return self::config(null, static function (string $config) use ($directory, $store, $password): array {
            $key = self::rsa($config);
            $csr = openssl_csr_new(['commonName'=>'POS Local CA '.$store], $key, ['config'=>$config,'digest_alg'=>'sha256']);
            if ($csr === false) self::fail('Cannot create CA request.');
            $cert = openssl_csr_sign($csr, null, $key, 1825, ['config'=>$config,'digest_alg'=>'sha256','x509_extensions'=>'v3_ca'], random_int(1, PHP_INT_MAX));
            if ($cert === false || !openssl_x509_export($cert, $public) || !openssl_pkey_export($key, $private, $password, ['config'=>$config,'encrypt_key'=>true,'encrypt_key_cipher'=>OPENSSL_CIPHER_AES_256_CBC])) self::fail('Cannot create encrypted CA key and certificate.');
            if (!str_contains($private, 'ENCRYPTED')) self::fail('CA private key must be encrypted.');
            self::write($directory.'/ca-key.pem', $private, true);
            self::write($directory.'/ca.pem', $public);
            $der = base64_decode(preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $public), true);
            if ($der === false) self::fail('Cannot create public DER CA certificate.');
            self::write($directory.'/ca.crt', $der);
            return ['store'=>$store,'ca_fingerprint_sha256'=>openssl_x509_fingerprint($cert,'sha256'),'public_ca'=>$directory.'/ca.crt','private_key_offline'=>true];
        });
    }

    public static function request(string $directory, string $store, string $ip): array
    {
        self::store($store); if (!self::privateIp($ip)) self::fail('Invalid private IPv4.');
        $directory = self::directory($directory);
        return self::config($ip, static function (string $config) use ($directory, $store, $ip): array {
            $key = self::rsa($config);
            $csr = openssl_csr_new(['commonName'=>'POS LAN '.$store], $key, ['config'=>$config,'digest_alg'=>'sha256']);
            if ($csr === false || !openssl_csr_export($csr, $request) || !openssl_pkey_export($key,$private,null,['config'=>$config,'encrypt_key'=>false])) self::fail('Cannot create server key and CSR.');
            self::write($directory.'/server-key.pem', $private, true);
            self::write($directory.'/server.csr', $request);
            return ['store'=>$store,'requested_ip'=>$ip,'csr'=>$directory.'/server.csr','private_key_remains_local'=>true];
        });
    }

    public static function sign(string $caDir, string $csrPath, string $store, string $ip, string $output, string $password): array
    {
        self::store($store); self::passphrase($password); if (!self::privateIp($ip)) self::fail('Invalid private IPv4.');
        $caPem = self::pem($caDir.'/ca.pem'); $ca = openssl_x509_read($caPem);
        $caKey = openssl_pkey_get_private(self::pem($caDir.'/ca-key.pem'), $password);
        if ($ca === false || $caKey === false || !openssl_x509_check_private_key($ca,$caKey)) self::fail('Incorrect offline CA key or password.');
        $caInfo = self::validCa($ca, null);
        if (($caInfo['subject']['CN'] ?? null) !== 'POS Local CA '.$store || $caInfo['validTo_time_t'] < time()+366*86400) self::fail('CA belongs to another shop or expires too soon.');
        $csr = self::pem($csrPath); $subject = openssl_csr_get_subject($csr); $publicKey = openssl_csr_get_public_key($csr);
        if ($subject === false || ($subject['CN'] ?? null) !== 'POS LAN '.$store || $publicKey === false) self::fail('CSR does not identify the approved shop.');
        $details = openssl_pkey_get_details($publicKey);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 3072) self::fail('Server CSR requires RSA 3072 bits or greater.');
        return self::config($ip, static function (string $config) use ($csr,$ca,$caKey,$output,$ip): array {
            // Use explicit approved SANs; do not copy untrusted CSR extensions.
            $cert = openssl_csr_sign($csr,$ca,$caKey,365,['config'=>$config,'digest_alg'=>'sha256','x509_extensions'=>'v3_server'],random_int(1,PHP_INT_MAX));
            if ($cert === false || !openssl_x509_export($cert,$public)) self::fail('Leaf certificate signing failed.');
            self::write($output,$public);
            return ['server_certificate'=>$output,'ip'=>$ip,'fingerprint_sha256'=>openssl_x509_fingerprint($cert,'sha256')];
        });
    }

    private static function validCa(OpenSSLCertificate $ca, ?string $expected): array
    {
        $info = openssl_x509_parse($ca);
        $fingerprint = openssl_x509_fingerprint($ca,'sha256');
        if ($expected !== null && (!preg_match('/\A[a-fA-F0-9]{64}\z/D',$expected) || !is_string($fingerprint) || !hash_equals(strtolower($expected),$fingerprint))) self::fail('CA fingerprint does not match independently trusted value.');
        $pub = openssl_pkey_get_public($ca);
        if ($info === false || $pub === false || openssl_x509_verify($ca,$pub)!==1 || !str_contains($info['extensions']['basicConstraints']??'','CA:TRUE')
            || !str_contains($info['extensions']['keyUsage']??'','Certificate Sign') || $info['validFrom_time_t']>time() || $info['validTo_time_t']<=time()) self::fail('Invalid or expired shop CA.');
        return $info;
    }

    public static function verify(string $caPath, string $certificate, string $keyPath, string $ip, string $fingerprint): array
    {
        if (!self::privateIp($ip)) self::fail('Invalid private IPv4.');
        $ca = openssl_x509_read(self::pem($caPath)); $leaf = openssl_x509_read(self::pem($certificate)); $key = openssl_pkey_get_private(self::pem($keyPath));
        if ($ca === false || $leaf === false || $key === false || !openssl_x509_check_private_key($leaf,$key)) self::fail('Certificate and server key do not match.');
        self::validCa($ca,$fingerprint); $pub = openssl_pkey_get_public($ca); $info = openssl_x509_parse($leaf);
        if ($pub === false || $info === false || openssl_x509_verify($leaf,$pub)!==1 || !str_contains($info['extensions']['basicConstraints']??'','CA:FALSE')
            || !str_contains($info['extensions']['extendedKeyUsage']??'','TLS Web Server Authentication') || $info['validFrom_time_t']>time() || $info['validTo_time_t']<=time()+86400) self::fail('Invalid, expired or untrusted POS server certificate.');
        $san = array_map('trim',explode(',',$info['extensions']['subjectAltName']??'')); sort($san);
        $expected=['IP Address:'.$ip,'IP Address:127.0.0.1'];sort($expected);
        if ($san !== $expected) self::fail('Server certificate must cover exactly the approved LAN and loopback IPs.');
        return ['verified'=>true,'ip'=>$ip,'loopback'=>'127.0.0.1','ca_fingerprint_sha256'=>strtolower($fingerprint),'expires_utc'=>gmdate('c',$info['validTo_time_t'])];
    }
}
