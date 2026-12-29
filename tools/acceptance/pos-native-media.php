<?php

declare(strict_types=1);

// Disposable native Windows CI only. Render the real LAN TLS template with
// both listeners constrained to loopback: no physical network or OS CA changes.
require_once __DIR__.'/../deployment/PosWindowsLanConfig.php';

if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true' || PHP_OS_FAMILY !== 'Windows'
    || ($argv[2] ?? '') !== 'C:/POSLab'.getenv('GITHUB_RUN_ID')) {
    throw new RuntimeException('Disposable Windows CI only.');
}
$root = $argv[2];
$work = $argv[3] ?? '';
if (!preg_match('~^'.preg_quote($root, '~').'/control/media-lab-[a-f0-9]{32}$~D', $work) || !is_dir($work)) {
    throw new RuntimeException('Expected isolated media fixture directory.');
}
$logo = $root.'/media/pos-native-logo-fixture.png';
$ca = $work.'/ca/ca.pem';
$http = filter_var($argv[5] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
$tls = filter_var($argv[6] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
if ($http === false || $tls === false || $http === $tls || $http === 18091 || $tls === 18091) {
    throw new RuntimeException('Expected two distinct disposable fixture ports.');
}
if ($argv[1] === 'prepare') {
    $release = $argv[4];
    $original = file_get_contents($root.'/config/app/.env');
    $ip = '192.168.77.2';
    $conf = PosWindowsLanConfig::apache($root, $release, $http, $tls, $ip, 24, PosWindowsConfig::apacheLocal($root, $release, $http));
    $conf = str_replace(
        ["Listen $ip:$tls https\n", "<VirtualHost 127.0.0.1:$tls $ip:$tls>", 'Require ip 127.0.0.1 192.168.77.0/24',
            "$root/config/tls/active/", "$root/config/app", "$root/logs/apache/"],
        ['', "<VirtualHost 127.0.0.1:$tls>", 'Require ip 127.0.0.1',
            "$work/server/", "$work", "$work/"],
        $conf,
        $count
    );
    if ($count !== 11 || preg_match_all('/^Listen 127\.0\.0\.1:\d+(?: https)?$/m', $conf) !== 2
        || preg_match_all('/^Listen /m', $conf) !== 2) {
        throw new RuntimeException('Unexpected TLS configuration layout; refusing to start.');
    }
    $password = bin2hex(random_bytes(24));
    $identity = PosLanCertificate::createCa($work.'/ca', 'native-media-lab', $password);
    PosLanCertificate::request($work.'/server', 'native-media-lab', $ip);
    PosLanCertificate::sign($work.'/ca', $work.'/server/server.csr', 'native-media-lab', $ip, $work.'/server/server.pem', $password);
    PosLanCertificate::verify($ca, $work.'/server/server.pem', $work.'/server/server-key.pem', $ip, $identity['ca_fingerprint_sha256']);
    file_put_contents($work.'/httpd.conf', $conf);
    file_put_contents($work.'/.env', PosWindowsLanConfig::environment($original, $ip, $tls));
    if (file_exists($logo)) {
        throw new RuntimeException('Refusing to overwrite media.');
    }
    $image = imagecreatetruecolor(16, 16);
    if (!imagepng($image, $logo)) {
        throw new RuntimeException('Cannot create raster fixture.');
    }
    exit;
}
if (!in_array($argv[1], ['http', 'tls'], true)) {
    throw new RuntimeException('Unknown media test phase.');
}
$base = $argv[1] === 'http' ? 'http://127.0.0.1:18091/' : 'https://127.0.0.1:'.$tls.'/';
function request(string $url, string $ca): array
{
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 8, CURLOPT_PROXY => '', CURLOPT_CAINFO => $ca,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $headers, $body];
}
for ($attempt = 0; $attempt < 20; $attempt++) {
    [$status, , $body] = request($base.'login', $ca);
    if ($status === 200) {
        break;
    }
    usleep(500000);
}
if ($status !== 200 || !str_contains(html_entity_decode($body), $base.'login/logo')) {
    throw new RuntimeException('Configured logo missing from native login page.');
}
[$status, $headers, $body] = request($base.'login/logo?file=unrelated.png', $ca);
if ($status !== 200 || strtolower(trim(explode(';', $headers['content-type'] ?? '')[0])) !== 'image/png'
    || !str_contains($headers['cache-control'] ?? '', 'no-store')
    || ($headers['x-content-type-options'] ?? '') !== 'nosniff'
    || !hash_equals(hash_file('sha256', $logo), hash('sha256', $body))) {
    throw new RuntimeException('Persistent raster did not resolve as the exact safe public logo.');
}
[$status] = request($base.'uploads/pos-native-media-fixture.php', $ca);
if (!in_array($status, [403, 404], true)) {
    throw new RuntimeException('Native Apache private upload execution deny rule regressed.');
}
echo "PASS configured persistent logo over $base and private upload deny rule.\n";
