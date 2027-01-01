<?php
/** Disposable archive parity/negative-control test; never builds or signs a release. */
declare(strict_types=1);

function expectPair(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function tinyPackage(string $dir, string $commit, int $sequence, array $files): void
{
    expectPair(mkdir($dir, 0700), 'Cannot create test package directory.');
    $zip = new ZipArchive();
    expectPair($zip->open($dir . '/release.zip', ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Cannot create disposable ZIP.');
    $inventory = [];
    foreach ($files as $path => $content) {
        expectPair($zip->addFromString($path, $content), 'Cannot add test file.');
        expectPair($zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, 0100644 << 16), 'Cannot set regular-file attributes.');
        $inventory[$path] = ['bytes' => strlen($content), 'sha256' => hash('sha256', $content)];
    }
    expectPair($zip->close(), 'Cannot close disposable ZIP.');
    $version = '3.4.' . $sequence;
    $manifest = [
        'format' => 1, 'id' => $version . '-' . $commit, 'version' => $version, 'commit' => $commit,
        'sequence' => $sequence, 'created_utc' => '2027-01-01T00:00:00+00:00', 'archive_bytes' => filesize($dir . '/release.zip'),
        'archive_sha256' => hash_file('sha256', $dir . '/release.zip'), 'files' => $inventory,
    ];
    file_put_contents($dir . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    file_put_contents($dir . '/sbom.cdx.json', '{}');
    file_put_contents($dir . '/build-evidence.json', json_encode([
        'source_commit' => $commit, 'sequence' => $sequence, 'version' => $version, 'archive_sha256' => $manifest['archive_sha256'],
        'file_manifest_sha256' => hash_file('sha256', $dir . '/manifest.json'), 'sbom_sha256' => hash_file('sha256', $dir . '/sbom.cdx.json'),
    ], JSON_THROW_ON_ERROR));
}

function verifyPair(string $base, string $candidate, string $mode, bool $pass, string $expected = ''): array
{
    $output = [];
    $code = -1;
    $args = [PHP_BINARY, __DIR__ . '/pos-private-fast-fixture.php', $mode, $base, $candidate, str_repeat('a', 40), str_repeat('b', 40)];
    exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $code);
    $raw = implode("\n", $output);
    expectPair(($code === 0) === $pass, 'Unexpected package pair verifier exit: ' . basename($candidate) . ': ' . $raw);
    if (!$pass) {
        expectPair(str_contains($raw, $expected), 'Wrong rejection reason: ' . $raw);
        echo 'PASS refused ', basename($candidate), ': ', $expected, PHP_EOL;
        return [];
    }
    echo 'PASS verified ', basename($candidate), ' via ', $mode, PHP_EOL;
    return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
}

$tmp = sys_get_temp_dir() . '/pos-private-schema-pair-' . bin2hex(random_bytes(12));
expectPair(mkdir($tmp, 0700), 'Cannot create test workspace.');
try {
    $policy = json_decode(file_get_contents(dirname(__DIR__) . '/deployment/pos-private-app-scope-policy.json'), true, flags: JSON_THROW_ON_ERROR);
    $migrations = $policy['schema_migrations'] ?? [];
    expectPair(is_array($migrations) && count($migrations) > 0, 'No reviewed schema migrations in policy.');
    // Tiny archives have required ordinary package members but are deliberately not executable.
    $ordinary = array_fill_keys([
        'app/Config/Paths.php', 'public/index.php', 'public/.htaccess', 'public/uploads/.htaccess',
        'writable/.htaccess', 'writable/uploads/importCustomers.csv', '.env.example', 'vendor/autoload.php',
        'vendor/composer/installed.php', 'spark', 'composer.json', 'composer.lock', 'LICENSE', 'public/resources/js/fixture.js',
    ], 'Synthetic test only');
    $oldMigration = 'app/Database/Migrations/20261231020000_ItemUnitLineSnapshots.php';
    $oldFiles = $ordinary + [$oldMigration => '<?php // original migration fixture'];
    $addedFiles = [];
    $targetSchema = 0;
    foreach ($migrations as $path => $entry) {
        $bytes = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        expectPair(is_string($bytes) && hash('sha256', $bytes) === $entry['sha256'], 'Reviewed migration file differs from policy.');
        $addedFiles[$path] = $bytes;
        $targetSchema = max($targetSchema, (int) substr($path, strlen('app/Database/Migrations/'), 14));
    }
    tinyPackage($tmp . '/base', str_repeat('a', 40), 7, $oldFiles);
    $make = static fn(string $name, array $files) => tinyPackage($tmp . '/' . $name, str_repeat('b', 40), 8, $files);
    $candidate = $oldFiles + $addedFiles;
    $make('schema', $candidate);
    $proof = verifyPair($tmp . '/base', $tmp . '/schema', 'verify-schema', true);
    expectPair($proof['schema_from'] === 20261231020000 && $proof['schema_to'] === $targetSchema
        && count($proof['schema_migrations']) === count($addedFiles), 'Reviewed schema proof does not identify all additions.');
    verifyPair($tmp . '/base', $tmp . '/schema', 'verify', false, 'Protected application contract differs');
    $make('mutated-added', array_replace($candidate, [array_key_first($addedFiles) => '<?php // unreviewed byte change']));
    verifyPair($tmp . '/base', $tmp . '/mutated-added', 'verify-schema', false, 'Added migration differs from reviewed bytes');
    $make('mutated-old', array_replace($candidate, [$oldMigration => '<?php // changed published migration']));
    verifyPair($tmp . '/base', $tmp . '/mutated-old', 'verify-schema', false, 'Protected application contract differs');
    $removed = $candidate;
    unset($removed[$oldMigration]);
    $make('removed-old', $removed);
    verifyPair($tmp . '/base', $tmp . '/removed-old', 'verify-schema', false, 'Protected application contract differs');
    $make('unreviewed-added', $candidate + ['app/Database/Migrations/20990101000000_Unreviewed.php' => '<?php // unreviewed migration']);
    verifyPair($tmp . '/base', $tmp . '/unreviewed-added', 'verify-schema', false, 'Protected application contract differs');
    $make('protected-config', array_replace($candidate, ['app/Config/Paths.php' => '<?php // changed protected configuration']));
    verifyPair($tmp . '/base', $tmp . '/protected-config', 'verify-schema', false, 'Protected application contract differs');
    $make('no-schema', $oldFiles);
    verifyPair($tmp . '/base', $tmp . '/no-schema', 'verify', true);
    verifyPair($tmp . '/base', $tmp . '/no-schema', 'verify-schema', false, 'Schema migration does not advance reviewed prior schema');
    echo 'PASS 9 exact schema pair controls.', PHP_EOL;
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($tmp);
}
