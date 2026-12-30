<?php

declare(strict_types=1);

// Disposable native Windows CI only. Render the real LAN TLS template with
// with an intentionally absent approved LAN address and a closed fixture gate.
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
    // Retain both real virtual hosts, the wildcard socket and all destination/source checks.
    $conf = str_replace(
        ["$root/config/tls/active/", "$root/config/app", "$root/logs/apache/",
            "$root/config/apache/update-block.flag", "$root/config/apache/lan-enabled.flag"],
        ["$work/server/", "$work", "$work/", "$work/update-block.flag", "$work/lan-enabled.flag"],
        $conf,
        $count
    );
    if ($count !== 12 || preg_match_all('/^Listen 127\.0\.0\.1:\d+$/m', $conf) !== 1
        || preg_match_all('/^Listen 0\.0\.0\.0:\d+ https$/m', $conf) !== 1
        || preg_match_all('/^Listen /m', $conf) !== 2 || is_file($work.'/lan-enabled.flag')) {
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
function request(string $url, string $ca, array $extra = []): array
{
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, $extra + [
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
if ($argv[1] === 'tls') {
    // An absent approved address must not prevent the cashier from reaching
    // the real TLS login. Host spoofing must not convert loopback to LAN.
    [$status] = request($base.'login', $ca, [CURLOPT_HTTPHEADER => ['Host: 192.168.77.2:'.$tls]]);
    if ($status !== 403) {
        throw new RuntimeException('The loopback virtual host accepted a forged LAN Host.');
    }
    // Native runner's other assigned address is not the approved destination.
    $unexpected = $argv[7] ?? '';
    if (!filter_var($unexpected, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || in_array($unexpected, ['127.0.0.1', '192.168.77.2'], true)) {
        throw new RuntimeException('Expected a distinct actual runner IPv4 for denial test.');
    }
    // CONNECT_TO keeps certificate verification and the approved Host, but
    // connects to the actual unapproved interface. Must be denied by Apache.
    [$status] = request('https://192.168.77.2:'.$tls.'/login', $ca, [CURLOPT_CONNECT_TO => ['192.168.77.2:'.$tls.':'.$unexpected.':'.$tls]]);
    if ($status !== 403) {
        throw new RuntimeException('The wildcard TLS virtual host did not prove denial on another destination: '.$status);
    }
    file_put_contents($work.'/update-block.flag', 'fixture');
    try {
        [$status] = request($base.'login', $ca);
        if ($status !== 503) throw new RuntimeException('Local maintenance barrier regressed.');
    } finally {
        unlink($work.'/update-block.flag');
    }
    [$status, $headers] = request('http://127.0.0.1:'.$http.'/login', $ca);
    if ($status !== 302 || ($headers['location'] ?? '') !== $base.'login') {
        throw new RuntimeException('Original loopback shortcut no longer redirects to TLS.');
    }
    echo "PASS TLS starts with the approved LAN IP absent; forged Host, wrong destination and maintenance barrier denied.\n";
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
