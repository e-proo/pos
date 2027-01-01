<?php
/**
 * Private application update lab fixture, NOT publisher or release authority.
 * Verifies exact preceding/candidate unsigned archives and prepares only
 * disposable Windows lab packages. No production signing or provider access.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/deployment/PosApplicationPackage.php';
require_once dirname(__DIR__) . '/deployment/PosUpdateTrustStore.php';

function fixtureRequire(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fixtureHash(string $path): string
{
    fixtureRequire(is_file($path) && !is_link($path), 'Missing ordinary artifact file.');
    return hash_file('sha256', $path) ?: throw new RuntimeException('Cannot hash artifact.');
}

function fixtureManifest(string $path, string $commit): array
{
    fixtureRequire(preg_match('/\A[a-f0-9]{40}\z/D', $commit) === 1, 'Exact source identity required.');
    $manifest = PosRelease::inspectUnsignedApplication($path . '/release.zip', $path . '/manifest.json');
    $build = json_decode(file_get_contents($path . '/build-evidence.json'), true, flags: JSON_THROW_ON_ERROR);
    fixtureRequire($manifest['commit'] === $commit && $build['source_commit'] === $commit &&
        $build['sequence'] === $manifest['sequence'] && $build['version'] === $manifest['version'] &&
        $build['archive_sha256'] === fixtureHash($path . '/release.zip') &&
        $build['file_manifest_sha256'] === fixtureHash($path . '/manifest.json') &&
        $build['sbom_sha256'] === fixtureHash($path . '/sbom.cdx.json'), 'Exact artifact identity differs.');
    return $manifest;
}

/** Composer records the application root SHA twice. Normalize only those
 * exact generated references; never execute PHP from an unsigned archive. */
function fixtureRootReference(string $dir, string $commit): string
{
    $zip = new ZipArchive();
    fixtureRequire($zip->open($dir . '/release.zip', ZipArchive::RDONLY) === true, 'Cannot inspect generated metadata.');
    try {
        $raw = $zip->getFromName('vendor/composer/installed.php');
    } finally {
        $zip->close();
    }
    fixtureRequire(is_string($raw) && strlen($raw) < 1048576, 'Invalid generated dependency metadata.');
    $count = 0;
    $normalized = str_replace("'reference' => '" . $commit . "'", "'reference' => '<root-commit>'", $raw, $count);
    fixtureRequire($count === 2, 'Unexpected Composer root reference count.');
    return $normalized;
}

/** Composer metadata is parsed as data, never included or executed. */
function fixtureZipBytes(string $dir, string $path, int $limit = 1048576): string
{
    $zip = new ZipArchive();
    fixtureRequire($zip->open($dir . '/release.zip', ZipArchive::RDONLY) === true, 'Cannot inspect verified ZIP.');
    try {
        $entry = $zip->statName($path);
        fixtureRequire(is_array($entry) && $entry['size'] < $limit, 'Missing or oversized generated application member.');
        $raw = $zip->getFromName($path);
    } finally {
        $zip->close();
    }
    fixtureRequire(is_string($raw) && strlen($raw) === $entry['size'], 'Cannot read verified application member.');
    return $raw;
}

function fixtureAppMap(string $dir, string $path): array
{
    $raw = fixtureZipBytes($dir, $path, 16 * 1024 * 1024);
    $static = $path === 'vendor/composer/autoload_static.php';
    $opening = $static ? "    public static \$classMap = array (\n" : "return array(\n";
    $closing = $static ? "    );\n" : ");\n";
    $indent = $static ? '        ' : '    ';
    $target = $static ? "__DIR__ . '/../..' . " : '$baseDir . ';
    $at = strpos($raw, $opening);
    fixtureRequire($at !== false && substr_count($raw, $opening) === 1, 'Unexpected Composer class map format.');
    $start = $at + strlen($opening);
    $end = strpos($raw, $closing, $start);
    fixtureRequire($end !== false, 'Unclosed Composer class map.');
    $entries = [];
    foreach (explode("\n", substr($raw, $start, $end - $start)) as $line) {
        $prefix = $indent . "'";
        if (!str_starts_with($line, $prefix . 'App' . '\\\\')) {
            continue;
        }
        $parts = explode("' => ", substr($line, strlen($prefix)), 2);
        $segments = explode('\\\\', $parts[0]);
        fixtureRequire(count($parts) === 2 && count($segments) >= 2 && $segments[0] === 'App', 'Malformed App class mapping.');
        foreach ($segments as $segment) {
            fixtureRequire(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $segment) === 1, 'Invalid App class mapping identity.');
        }
        $class = implode('\\', $segments);
        $source = 'app/' . implode('/', array_slice($segments, 1)) . '.php';
        // Canonical PSR-4 App target only, with no executable expression or
        // remapping to another class, package, or path.
        $expected = $prefix . $parts[0] . "' => " . $target . "'/" . $source . "',";
        fixtureRequire($line === $expected && !isset($entries[$class]), 'Unsafe or duplicate App class mapping.');
        $entries[$class] = ['path' => $source, 'line' => $line . "\n"];
    }
    $keys = array_keys($entries);
    $sorted = $keys;
    sort($sorted, SORT_STRING);
    fixtureRequire($keys === $sorted, 'Composer App class entries must be ordered.');
    return ['raw' => $raw, 'entries' => $entries, 'paths' => array_map(static fn(array $row): string => $row['path'], $entries)];
}

function fixtureGitRead(array $arguments, int $limit = 1048576): string
{
    $pipes = [];
    $process = proc_open(array_merge(['git', '-C', dirname(__DIR__, 2)], $arguments),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    fixtureRequire(is_resource($process), 'Cannot verify mapped Git source.');
    fclose($pipes[0]);
    $source = stream_get_contents($pipes[1], $limit);
    $bounded = is_string($source) && strlen($source) < $limit;
    if (!$bounded) {
        proc_terminate($process);
    }
    fclose($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($process);
    fixtureRequire($bounded && $code === 0, 'Cannot read exact mapped Git object.');
    return $source;
}

/** Verify archive presence (or absence) against its named Git revision,
 * independent of changed generated metadata. No interpolation or eval. */
function fixtureSourceBytes(string $dir, array $manifest, string $commit, string $path): ?string
{
    fixtureRequire(preg_match('/\A[a-f0-9]{40}\z/D', $commit) === 1
        && preg_match('~\Aapp/(?:[A-Za-z_][A-Za-z0-9_]*/)*[A-Za-z_][A-Za-z0-9_]*\.php\z~D', $path) === 1,
        'Unsafe exact application source identity.');
    $tree = fixtureGitRead(['ls-tree', '--full-tree', '-z', $commit, '--', $path], 4096);
    if (!isset($manifest['files'][$path])) {
        fixtureRequire($tree === '', 'Mapped App member missing from package but exists in Git: ' . $path);
        return null;
    }
    fixtureRequire(preg_match('~\A100(?:644|755) blob [a-f0-9]{40}\t' . preg_quote($path, '~') . '\x00\z~D', $tree) === 1,
        'Mapped application Git source is not an ordinary file: ' . $path);
    $raw = fixtureZipBytes($dir, $path);
    $source = fixtureGitRead(['show', $commit . ':' . $path]);
    fixtureRequire(hash('sha256', $raw) === $manifest['files'][$path]['sha256']
        && hash_equals(hash('sha256', $raw), hash('sha256', $source)), 'Mapped App member does not match exact Git source: ' . $path);
    return $raw;
}

/** Recognize named declarations without executing the reviewed PHP source. */
function fixtureDeclaresClass(string $raw, string $class): bool
{
    $tokens = token_get_all($raw, TOKEN_PARSE);
    $namespace = null;
    $previous = null;
    $found = 0;
    $trivia = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], $trivia, true)) {
            continue;
        }
        if (is_array($token) && $token[0] === T_NAMESPACE) {
            fixtureRequire($namespace === null, 'Multiple namespaces in mapped application source.');
            $namespace = '';
            for (++$i; $i < $count && $tokens[$i] !== ';'; $i++) {
                $part = $tokens[$i];
                if (is_array($part) && in_array($part[0], $trivia, true)) {
                    continue;
                }
                fixtureRequire(is_array($part) && in_array($part[0], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED], true),
                    'Unsupported namespace syntax in mapped application class.');
                $namespace .= $part[1];
            }
            fixtureRequire($i < $count && ($namespace === 'App' || str_starts_with($namespace, 'App\\')), 'Mapped class namespace is not App.');
            $previous = ';';
            continue;
        }
        if (is_array($token) && in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
            && !(is_array($previous) && $previous[0] === T_DOUBLE_COLON)) {
            for ($j = $i + 1; $j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], $trivia, true); $j++) {
                // Skip trivia before a possible name.
            }
            $name = $tokens[$j] ?? null;
            if (is_array($name) && $name[0] === T_STRING && $namespace . '\\' . $name[1] === $class) {
                $found++;
            }
        }
        $previous = $token;
    }
    return $found === 1;
}

function fixtureVerifyGeneratedMaps(string $base, string $candidate, array $old, array $new): void
{
    $paths = ['vendor/composer/autoload_classmap.php', 'vendor/composer/autoload_static.php'];
    $before = [];
    $after = [];
    foreach ($paths as $path) {
        $before[] = fixtureAppMap($base, $path);
        $after[] = fixtureAppMap($candidate, $path);
    }
    fixtureRequire($before[0]['paths'] === $before[1]['paths'] && $after[0]['paths'] === $after[1]['paths'],
        'Generated Composer App class maps disagree.');
    $changed = [];
    foreach (array_unique(array_merge(array_keys($before[0]['paths']), array_keys($after[0]['paths']))) as $class) {
        $oldPath = $before[0]['paths'][$class] ?? null;
        $newPath = $after[0]['paths'][$class] ?? null;
        if ($oldPath === $newPath) {
            continue;
        }
        $changed[] = $class;
        $sourcePath = $oldPath ?? $newPath;
        fixtureRequire(($old['files'][$sourcePath] ?? null) !== ($new['files'][$sourcePath] ?? null),
            'Generated App map changed without matching application source delta.');
        foreach ([[$base, $old, $oldPath], [$candidate, $new, $newPath]] as [$dir, $manifest, $mapped]) {
            $raw = fixtureSourceBytes($dir, $manifest, $manifest['commit'], $mapped ?? $sourcePath);
            if ($mapped !== null) {
                fixtureRequire($raw !== null && fixtureDeclaresClass($raw, $class),
                    'Mapped Git source does not declare the exact class: ' . $class);
            } else {
                fixtureRequire($raw === null || !fixtureDeclaresClass($raw, $class),
                    'Generated App mapping absent despite existing class: ' . $class);
            }
        }
    }
    // Strip only individual app mapping rows whose source/declaration delta
    // was independently verified. All unchanged rows, dependency entries,
    // Composer namespace prefixes and surrounding executable bytes must match.
    foreach ($before as $i => $oldMap) {
        $newMap = $after[$i];
        $a = $oldMap['raw'];
        $b = $newMap['raw'];
        foreach ($changed as $class) {
            if (isset($oldMap['entries'][$class])) {
                $a = str_replace($oldMap['entries'][$class]['line'], '', $a, $count);
                fixtureRequire($count === 1, 'Ambiguous generated App class removal.');
            }
            if (isset($newMap['entries'][$class])) {
                $b = str_replace($newMap['entries'][$class]['line'], '', $b, $count);
                fixtureRequire($count === 1, 'Ambiguous generated App class addition.');
            }
        }
        fixtureRequire($a === $b, 'Protected Composer generated metadata changed outside verified App class rows.');
    }
}

function fixturePair(string $base, string $candidate, string $baseCommit, string $headCommit, bool $schemaMigration = false): array
{
    $old = fixtureManifest($base, $baseCommit);
    $new = fixtureManifest($candidate, $headCommit);
    fixtureRequire($baseCommit !== $headCommit && $new['sequence'] === $old['sequence'] + 1, 'Wrong application sequence.');
    $required = ['.env.example', 'composer.lock', 'composer.json', 'spark', 'public/.htaccess'];
    foreach ($required as $path) {
        fixtureRequire(isset($old['files'][$path], $new['files'][$path]), 'Required protected file missing.');
    }
    $generatedMaps = ['vendor/composer/autoload_classmap.php', 'vendor/composer/autoload_static.php'];
    foreach ($generatedMaps as $path) {
        if (($old['files'][$path] ?? null) !== ($new['files'][$path] ?? null)) {
            fixtureVerifyGeneratedMaps($base, $candidate, $old, $new);
            break;
        }
    }
    $schema = 0;
    $targetSchema = 0;
    $policy = [];
    $additions = [];
    if ($schemaMigration) {
        $contract = json_decode(file_get_contents(dirname(__DIR__) . '/deployment/pos-private-app-scope-policy.json'), true, flags: JSON_THROW_ON_ERROR);
        $policy = $contract['schema_migrations'] ?? [];
        fixtureRequire(is_array($policy) && count($policy) > 0, 'Missing reviewed schema migration policy.');
    }
    foreach (array_unique(array_merge(array_keys($old['files']), array_keys($new['files']))) as $path) {
        if (in_array($path, $required, true) || str_starts_with($path, 'app/Config/') || str_starts_with($path, 'app/Database/') || str_starts_with($path, 'vendor/')) {
            if ($path === 'vendor/composer/installed.php' && ($old['files'][$path] ?? null) !== ($new['files'][$path] ?? null)) {
                fixtureRequire(fixtureRootReference($base, $baseCommit) === fixtureRootReference($candidate, $headCommit), 'Dependency metadata changed beyond exact application root reference.');
            } elseif (in_array($path, $generatedMaps, true)) {
                // Joint class-map proof above already compared all affected bytes.
            } elseif ($schemaMigration && !isset($old['files'][$path]) && isset($new['files'][$path], $policy[$path])
                && preg_match('~\Aapp/Database/Migrations/\d{14}_[A-Za-z0-9_]+\.php\z~D', $path)) {
                $digest = $policy[$path]['sha256'] ?? null;
                fixtureRequire(is_string($digest) && preg_match('/\A[a-f0-9]{64}\z/D', $digest) === 1
                    && $new['files'][$path]['sha256'] === $digest, 'Added migration differs from reviewed bytes: ' . $path);
                $additions[] = ['path' => $path, 'sha256' => $digest];
            } else {
                fixtureRequire(($old['files'][$path] ?? null) === ($new['files'][$path] ?? null), 'Protected application contract differs: ' . $path);
            }
        }
        if (preg_match('~\Aapp/Database/Migrations/(\d{14})_~D', $path, $match)) {
            if (isset($old['files'][$path])) $schema = max($schema, (int) $match[1]);
            if (isset($new['files'][$path])) $targetSchema = max($targetSchema, (int) $match[1]);
        }
    }
    fixtureRequire($schema > 0, 'Missing source migration identity.');
    if ($schemaMigration) {
        fixtureRequire(count($additions) > 0 && $targetSchema > $schema, 'Schema migration does not advance reviewed prior schema.');
        foreach ($additions as $addition) {
            $stamp = (int) substr($addition['path'], strlen('app/Database/Migrations/'), 14);
            fixtureRequire($stamp > $schema, 'Added migration does not follow installed schema.');
        }
        usort($additions, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    } else {
        fixtureRequire($schema === $targetSchema, 'Fast update changes schema.');
    }
    return ['base' => $old, 'candidate' => $new, 'schema' => $schema, 'schema_to' => $targetSchema, 'schema_migrations' => $additions];
}

// Test key material is generated in memory; never load owner or provider keys.
function fixtureKey(): OpenSSLAsymmetricKey
{
    return openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA])
        ?: throw new RuntimeException('Disposable key generation failed.');
}

function fixturePem(OpenSSLAsymmetricKey $key): string
{
    return openssl_pkey_get_details($key)['key'];
}

function fixturePut(string $path, string $bytes): void
{
    fixtureRequire(!file_exists($path) && !is_link($path) && file_put_contents($path, $bytes) === strlen($bytes), 'Fixture output conflict.');
}

function fixtureNewDirectory(string $path): void
{
    fixtureRequire(!file_exists($path) && !is_link($path) && mkdir($path, 0700), 'Fixture directory already exists.');
}

function fixtureWindowsLab(string $lab): void
{
    fixtureRequire(PHP_OS_FAMILY === 'Windows' && getenv('GITHUB_ACTIONS') === 'true' &&
        is_string(getenv('RUNNER_TEMP')) && preg_match('/\A[0-9]+\z/D', getenv('GITHUB_RUN_ID') ?: '') === 1, 'Disposable hosted Windows only.');
    $root = realpath(getenv('RUNNER_TEMP'));
    $actual = realpath($lab);
    fixtureRequire($root !== false && $actual !== false && str_starts_with(strtolower($actual), strtolower($root) . DIRECTORY_SEPARATOR)
        && basename($actual) === 'pos-private-fast-lab' && !is_link($lab), 'Wrong fixture lab root.');
}

[$script, $mode, $base, $candidate, $baseCommit, $headCommit] = array_pad($argv, 6, '');
$schemaMigration = str_ends_with($mode, '-schema');
if ($schemaMigration) $mode = substr($mode, 0, -7);
fixtureRequire(in_array($mode, ['verify', 'stage-base', 'stage-update'], true), 'Invalid lab fixture request.');
$pair = fixturePair($base, $candidate, $baseCommit, $headCommit, $schemaMigration);
$old = $pair['base']; $new = $pair['candidate'];
$result = ['state' => 'private_fast_pair_verified_not_release_authority', 'prior_commit' => $old['commit'], 'candidate_commit' => $new['commit'],
    'prior_sequence' => $old['sequence'], 'candidate_sequence' => $new['sequence'], 'schema' => $pair['schema'],
    'prior_archive_sha256' => $old['archive_sha256'], 'candidate_archive_sha256' => $new['archive_sha256'],
    'prior_manifest_sha256' => fixtureHash($base . '/manifest.json'), 'candidate_manifest_sha256' => fixtureHash($candidate . '/manifest.json'),
    'protected_contract_unchanged' => true];
if ($schemaMigration) {
    $result['state'] = 'private_schema_pair_verified_not_release_authority';
    $result += ['schema_from' => $pair['schema'], 'schema_to' => $pair['schema_to'], 'schema_migrations' => $pair['schema_migrations']];
}
if ($mode === 'verify') {
    fixtureRequire($argc === 6, 'Unexpected verify arguments.');
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
$lab = $argv[6] ?? '';
fixtureWindowsLab($lab);
if ($mode === 'stage-base') {
    fixtureRequire($argc === 7, 'Unexpected lab base arguments.');
    $dir = $lab . '/base-lab-package';
    fixtureNewDirectory($dir);
    $key = fixtureKey();
    $old['version'] .= '-lab';
    $old['id'] = $old['version'] . '-' . $old['commit'];
    $raw = json_encode($old, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    fixtureRequire(openssl_sign($raw, $signature, $key, OPENSSL_ALGO_SHA256), 'Disposable base signature failed.');
    fixturePut($dir . '/manifest.json', $raw);
    fixturePut($dir . '/manifest.sig', base64_encode($signature));
    fixturePut($lab . '/base-lab-public.pem', fixturePem($key));
    fixtureRequire(copy($base . '/release.zip', $dir . '/release.zip'), 'Fixture copy failed.');
    $proof = PosRelease::verify($dir . '/release.zip', $dir . '/manifest.json', $dir . '/manifest.sig', $lab . '/base-lab-public.pem');
    fixtureRequire($proof['sequence'] === $old['sequence'] && fixtureHash($dir . '/release.zip') === $old['archive_sha256'], 'Base archive changed.');
    echo json_encode($result + ['base_lab_id' => $old['id']], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

fixtureRequire($argc === 9, 'Unexpected lab update arguments.');
$install = $argv[7];
$measuredSchema = $argv[8];
fixtureRequire($install === 'C:\\POSLab' . getenv('GITHUB_RUN_ID') && is_dir($install) && !is_link($install) &&
    ctype_digit($measuredSchema) && (int)$measuredSchema === $pair['schema'], 'Wrong disposable install/schema.');
$control = $install . '/control';
$state = json_decode(file_get_contents($control . '/installed.json'), true, flags: JSON_THROW_ON_ERROR);
fixtureRequire($state['sequence'] === $old['sequence'] && $state['release'] === $old['version'] . '-lab-' . $old['commit'], 'Lab base differs.');
$rt = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
fixtureRequire(is_array($rt) && count($rt) === 4 && ($rt['apache'] ?? null) === '2.4.72' &&
    ($rt['php'] ?? null) === '8.4.29' && ($rt['mariadb'] ?? null) === '11.8.9' &&
    is_string($rt['vc'] ?? null) && preg_match('/\A14\.[0-9]+\.[0-9]+\.[0-9]+\z/D', $rt['vc']) &&
    version_compare($rt['vc'], '14.52.37025.0', '>='), 'Unexpected measured Windows runtime.');

$now = time();
$rk = fixtureKey(); $ck = fixtureKey(); $pk = fixtureKey();
$keys = [$rk, $ck, $pk];
$id = static fn(OpenSSLAsymmetricKey $k) => PosUpdateTrust::publicKeyId(fixturePem($k));
$root = PosUpdateTrust::sign(['format' => 1, 'kind' => 'root', 'product' => 'pos', 'domain' => 'beta', 'version' => 1,
    'issued_at' => $now - 60, 'expires_at' => $now + 86400,
    'keys' => array_map(static fn($k) => ['id' => $id($k), 'pem' => fixturePem($k)], $keys),
    'roles' => ['root' => ['keyids' => [$id($rk)], 'threshold' => 1], 'catalog' => ['keyids' => [$id($ck)], 'threshold' => 1],
        'package' => ['keyids' => [$id($pk)], 'threshold' => 1]]], $rk);
$anchor = hash('sha256', $root);
PosUpdateTrustStore::initialize($control . '/update-trust', $root, $anchor, 'beta', $now);
fixtureNewDirectory($control . '/update-candidates');
fixturePut($control . '/update-trust.json', PosUpdateTrust::canonical(['format' => 1, 'domain' => 'beta',
    'anchor_sha256' => $anchor, 'initial_schema_version' => $pair['schema'], 'manager_version' => '1.0.0',
    'runtime_versions' => $rt, 'manager_sequence' => 1, 'runtime_sequence' => 1, 'installer_sequence' => 1]));
$approval = ['format' => 1, 'source_commit' => $headCommit, 'archive_sha256' => $new['archive_sha256'],
    'file_manifest_sha256' => fixtureHash($candidate . '/manifest.json'), 'build_evidence_sha256' => fixtureHash($candidate . '/build-evidence.json'),
    'sbom_sha256' => fixtureHash($candidate . '/sbom.cdx.json'), 'domain' => 'beta', 'root_version' => 1,
    'issued_at' => $now - 30, 'expires_at' => $now + 3600, 'visibility' => 'private',
    'notes' => 'Disposable exact-application fixture; NEVER publisher evidence or production approval.',
    'compatibility' => ['platform' => 'windows', 'architecture' => 'x64', 'manager_min' => '1.0.0', 'manager_max' => '1.0.0',
        'runtime_min' => $rt, 'runtime_max' => $rt, 'schema_from_min' => $pair['schema'], 'schema_from_max' => $pair['schema'],
        'schema_to' => $pair['schema_to'], 'migration' => $schemaMigration ? 'schema' : 'none', 'from_sequence_min' => $old['sequence'], 'from_sequence_max' => $old['sequence']]];
$approvalPath = $lab . '/fixture-approval.json';
fixturePut($approvalPath, PosUpdateTrust::canonical($approval));
$package = PosApplicationPackage::compose($candidate, $approvalPath);
$envelope = PosUpdateTrust::sign($package, $pk);
$catalog = PosUpdateTrust::sign(['format' => 1, 'kind' => 'catalog', 'product' => 'pos', 'domain' => 'beta', 'version' => 1,
    'root_version' => 1, 'issued_at' => $now - 30, 'expires_at' => $now + 3600, 'packages' => [PosApplicationPackage::catalogEntry($envelope)]], $ck);
$dir = $lab . '/fast-delivery';
fixtureNewDirectory($dir);
fixturePut($dir . '/package.json', $envelope);
fixturePut($dir . '/catalog.json', $catalog);
foreach (['release.zip', 'manifest.json'] as $name) {
    fixtureRequire(copy($candidate . '/' . $name, $dir . '/' . $name) && fixtureHash($candidate . '/' . $name) === fixtureHash($dir . '/' . $name), 'Exact fixture bytes changed.');
}
echo json_encode($result + ['disposable_root_sha256' => $anchor, 'candidate_envelope_sha256' => hash('sha256', $envelope)], JSON_THROW_ON_ERROR), PHP_EOL;
