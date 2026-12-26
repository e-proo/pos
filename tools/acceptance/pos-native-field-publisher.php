<?php

declare(strict_types=1);

// Public, disposable field-trial deliveries only. No customer, provider,
// production publisher, CI approval, or retained private key is involved.
require dirname(__DIR__) . '/deployment/PosManagerControl.php';
require_once dirname(__DIR__) . '/deployment/PosApplicationPackage.php';

if (getenv('GITHUB_ACTIONS') !== 'true' || PHP_OS_FAMILY !== 'Windows' || $argc !== 5) {
    throw new RuntimeException('Disposable hosted field publisher only.');
}
[, $source, $lab, $commit, $epoch] = $argv;
if (!preg_match('/\A[a-f0-9]{40}\z/D', $commit) || !ctype_digit($epoch)) {
    throw new RuntimeException('Field fixture source identity rejected.');
}
$out = $lab . '/field-public-kit';
$build = $lab . '/field-kit-build';
if (file_exists($out) || file_exists($build) || !mkdir($out, 0700) || !mkdir($build, 0700)) {
    throw new RuntimeException('New field fixture directories required.');
}
$now = time();
$schema = 0;
foreach (glob($source . '/app/Database/Migrations/*.php') ?: [] as $path) {
    if (preg_match('/\A(\d{14})_/', basename($path), $match)) {
        $schema = max($schema, (int) $match[1]);
    }
}
if (!$schema) {
    throw new RuntimeException('Migration ledger not found.');
}
function fieldKey(): OpenSSLAsymmetricKey
{
    return openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA])
        ?: throw new RuntimeException('Disposable field key generation failed.');
}
function fieldPem(OpenSSLAsymmetricKey $key): string
{
    return openssl_pkey_get_details($key)['key'];
}
function fieldKid(OpenSSLAsymmetricKey $key): string
{
    return PosUpdateTrust::publicKeyId(fieldPem($key));
}
function fieldPut(string $path, string $bytes): void
{
    if (file_exists($path) || file_put_contents($path, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Field fixture output failed.');
    }
}
$rootKey = fieldKey();
$catalogKey = fieldKey();
$packageKey = fieldKey();
$keys = [$rootKey, $catalogKey, $packageKey];
$expires = $now + 172800; // sufficient for the owner's next two days; TEST-only
$root = PosUpdateTrust::sign([
    'format' => 1, 'kind' => 'root', 'product' => 'pos', 'domain' => 'beta', 'version' => 1,
    'issued_at' => $now - 30, 'expires_at' => $now + 259200,
    'keys' => array_map(static fn ($key) => ['id' => fieldKid($key), 'pem' => fieldPem($key)], $keys),
    'roles' => [
        'root' => ['keyids' => [fieldKid($rootKey)], 'threshold' => 1],
        'catalog' => ['keyids' => [fieldKid($catalogKey)], 'threshold' => 1],
        'package' => ['keyids' => [fieldKid($packageKey)], 'threshold' => 1],
    ],
], $rootKey);
fieldPut($out . '/root.json', $root);
$rootPin = hash('sha256', $root);
fieldPut($out . '/root-sha.txt', $rootPin . PHP_EOL);

// This kit is for the CURRENT pinned runtime, not the older runtime upgrade lab.
$runtimeMin = ['apache' => '2.4.72', 'php' => '8.4.29', 'mariadb' => '11.8.9', 'vc' => '14.52.37025.0'];
$runtimeMax = $runtimeMin;
$runtimeMax['vc'] = '14.99.99999.0';
$approval = hash('sha256', 'POS disposable field fixture; NOT a commercial approval ' . $commit);
$entries = [];
function fieldEnvelope(string $name, string $dir, array $manifest, string $type, string $requiredManager): string
{
    global $out, $commit, $now, $expires, $schema, $runtimeMin, $runtimeMax, $approval, $packageKey, $entries;
    $m = [
        'format' => 1, 'kind' => 'package', 'product' => 'pos', 'domain' => 'beta', 'root_version' => 1,
        'issued_at' => $now - 30, 'expires_at' => $expires, 'release_id' => $manifest['id'],
        'version' => $manifest['version'], 'source_commit' => $commit, 'sequence' => $manifest['sequence'],
        'package_type' => $type, 'visibility' => 'private', 'approval_sha256' => $approval,
        'notes' => 'حزمة اختبار ميداني معزولة فقط؛ ليست إصدارًا تجاريًا.',
        'archive_sha256' => $manifest['archive_sha256'], 'archive_bytes' => $manifest['archive_bytes'],
        'file_manifest_sha256' => hash_file('sha256', $dir . '/manifest.json'),
        'compatibility' => [
            'platform' => 'windows', 'architecture' => 'x64', 'manager_min' => $requiredManager,
            'manager_max' => $requiredManager, 'runtime_min' => $runtimeMin, 'runtime_max' => $runtimeMax,
            'schema_from_min' => $schema, 'schema_from_max' => $schema, 'schema_to' => $schema,
            'migration' => 'none', 'from_sequence_min' => $manifest['sequence'] - 1,
            'from_sequence_max' => $manifest['sequence'] - 1,
        ],
    ];
    $signed = PosUpdateTrust::sign($m, $packageKey);
    $folder = $out . '/' . $name;
    if (!mkdir($folder, 0700)) {
        throw new RuntimeException('Field delivery folder exists.');
    }
    fieldPut($folder . '/package.json', $signed);
    foreach (['release.zip', 'manifest.json'] as $file) {
        if (!copy($dir . '/' . $file, $folder . '/' . $file)) {
            throw new RuntimeException('Field archive copy failed.');
        }
    }
    if (hash_file('sha256', $folder . '/release.zip') !== $m['archive_sha256']
        || filesize($folder . '/release.zip') !== $m['archive_bytes']
        || hash_file('sha256', $folder . '/manifest.json') !== $m['file_manifest_sha256']) {
        throw new RuntimeException('Field delivery identity differs.');
    }
    $entries[$name] = array_intersect_key($m, array_flip(['release_id', 'package_type', 'sequence', 'visibility', 'archive_bytes', 'archive_sha256']))
        + ['envelope_sha256' => hash('sha256', $signed)];
    return $signed;
}
function fieldCatalog(array $names, int $version): void
{
    global $out, $entries, $now, $expires, $catalogKey;
    $catalog = PosUpdateTrust::sign([
        'format' => 1, 'kind' => 'catalog', 'product' => 'pos', 'domain' => 'beta', 'version' => $version,
        'root_version' => 1, 'issued_at' => $now - 30, 'expires_at' => $expires,
        'packages' => array_map(static fn ($name) => $entries[$name], $names),
    ], $catalogKey);
    foreach ($names as $name) {
        fieldPut($out . '/' . $name . '/catalog.json', $catalog);
    }
}
$deploy = $source . '/tools/deployment';
foreach ([1, 2] as $seq) {
    $m = PosManagerRelease::build($deploy, $seq . '.0.0', $commit, $seq, $build, (int) $epoch);
    $dir = $m['directory'];
    fieldEnvelope('manager-' . $seq, $dir, PosManagerRelease::inspect($dir . '/release.zip', $dir . '/manifest.json'), 'manager', ($seq - 1) . '.0.0');
}
$app = PosApplicationPackage::build($source, '3.4.5-beta-lab-field-2', $commit, 2, $build, (int) $epoch);
$dir = $app['directory'];
fieldEnvelope('app-2', $dir, PosRelease::inspectUnsignedApplication($dir . '/release.zip', $dir . '/manifest.json'), 'application', '2.0.0');
fieldCatalog(['manager-1'], 1);
fieldCatalog(['manager-2', 'app-2'], 2);
// Verify the exact public deliveries with the real offline trust verifier,
// including ordering; no private key is used by verification.
$state = PosUpdateTrust::bootstrap($root, $rootPin, 'beta', $now);
$installed = [
    'domain' => 'beta', 'platform' => 'windows', 'architecture' => 'x64',
    'manager_version' => '0.0.0', 'runtime_versions' => $runtimeMin,
    'schema_version' => $schema,
    'sequences' => ['application' => 1, 'manager' => 0, 'runtime' => 0, 'installer' => 1],
];
foreach (['manager-1', 'manager-2', 'app-2'] as $name) {
    $folder = $out . '/' . $name;
    $catalog = file_get_contents($folder . '/catalog.json');
    $package = file_get_contents($folder . '/package.json');
    $state = PosUpdateTrust::acceptCatalog($root, $catalog, $state, $now)['state'];
    $role = str_starts_with($name, 'manager-') ? 'manager' : 'application';
    if ($name === 'manager-2') {
        // The app must remain blocked on manager 1, even with a signed catalog.
        $blocked = false;
        try {
            PosUpdateTrust::authorizePackage(
                $root, $catalog, file_get_contents($out . '/app-2/package.json'),
                $state, $installed, 'application', $now
            );
        } catch (RuntimeException $error) {
            $blocked = str_contains($error->getMessage(), 'Incompatible manager version');
        }
        if (!$blocked) {
            throw new RuntimeException('Field app accepted before manager prerequisite.');
        }
    }
    $verified = PosUpdateTrust::authorizePackage($root, $catalog, $package, $state, $installed, $role, $now);
    PosUpdateTrust::verifyPayloadFiles($verified['package'], $folder . '/release.zip', $folder . '/manifest.json');
    $state = $verified['state'];
    $installed['sequences'][$role] = $verified['package']['sequence'];
    if ($role === 'manager') {
        $installed['manager_version'] = $verified['package']['version'];
    }
}
if ($installed['manager_version'] !== '2.0.0' || $installed['sequences']['application'] !== 2) {
    throw new RuntimeException('Field delivery progression not verified.');
}

fieldPut($out . '/TEST-ONLY.json', json_encode([
    'format' => 1, 'state' => 'synthetic_field_trial_only', 'commercial' => false,
    'source_commit' => $commit, 'root_sha256' => $rootPin, 'expires_at' => $expires,
    'runtime_min' => $runtimeMin, 'runtime_max' => $runtimeMax, 'schema' => $schema,
    'steps' => ['initialize manager-1', 'install manager-2', 'install app-2'], 'entries' => $entries,
    'offline_trust_progression_verified' => true,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo 'PASS public-only private Beta field manager and app update fixtures; no production trust.' . PHP_EOL;
