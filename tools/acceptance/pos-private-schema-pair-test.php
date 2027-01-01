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

function verifyPair(string $base, string $candidate, string $mode, bool $pass, string $expected = '',
    ?string $fixture = null, ?string $baseCommit = null, ?string $candidateCommit = null): array
{
    $output = [];
    $code = -1;
    $args = [PHP_BINARY, $fixture ?? __DIR__ . '/pos-private-fast-fixture.php', $mode, $base, $candidate,
        $baseCommit ?? str_repeat('a', 40), $candidateCommit ?? str_repeat('b', 40)];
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

function pairGit(string $repo, array $arguments): string
{
    $output = [];
    $code = -1;
    exec(implode(' ', array_map('escapeshellarg', array_merge(['git', '-C', $repo], $arguments))) . ' 2>&1', $output, $code);
    expectPair($code === 0, 'Cannot construct disposable Git history: ' . implode("\n", $output));
    return implode("\n", $output);
}

function pairGeneratedMap(bool $static, bool $app, string $targetPath = '/app/Libraries/AutoloadFixture.php',
    string $dependencyPath = '/fixture-dependency.php', bool $duplicate = false): string
{
    $indent = $static ? '        ' : '    ';
    $target = $static ? "__DIR__ . '/../..' . " : '$baseDir . ';
    $vendor = $static ? "__DIR__ . '/..' . " : '$vendorDir . ';
    $header = $static ? "<?php\nclass FixtureMap {\n    public static \$classMap = array (\n" : "<?php\nreturn array(\n";
    if ($app) {
        $row = $indent . "'App\\\\Libraries\\\\AutoloadFixture' => " . $target . "'" . $targetPath . "',\n";
        $header .= $duplicate ? $row . $row : $row;
    }
    return $header . $indent . "'Vendor\\\\Dependency' => " . $vendor . "'" . $dependencyPath . "',\n" . ($static ? "    );\n}\n" : ");\n");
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

    // Test generated class-map parity with real, separate Git commits rather
    // than fake source digests. The verifier is copied into that repository,
    // so there is no optional source-root override in the real harness.
    $repo = $tmp . '/git-source';
    expectPair(mkdir($repo . '/app/Libraries', 0700, true) && mkdir($repo . '/tools/acceptance', 0700, true)
        && mkdir($repo . '/tools/deployment', 0700, true), 'Cannot create disposable source tree.');
    $fixture = $repo . '/tools/acceptance/pos-private-fast-fixture.php';
    copy(__DIR__ . '/pos-private-fast-fixture.php', $fixture);
    foreach (glob(dirname(__DIR__) . '/deployment/*.php') as $file) {
        copy($file, $repo . '/tools/deployment/' . basename($file));
    }
    pairGit($repo, ['init']);
    pairGit($repo, ['config', 'user.name', 'Synthetic fixture']);
    pairGit($repo, ['config', 'user.email', 'fixture@example.invalid']);
    pairGit($repo, ['config', 'commit.gpgsign', 'false']);
    pairGit($repo, ['config', 'core.hooksPath', $repo . '/unused-hooks']);
    file_put_contents($repo . '/app/Placeholder.php', '<?php // synthetic prior');
    pairGit($repo, ['add', 'app']);
    pairGit($repo, ['commit', '-m', 'Synthetic prior']);
    $gitOld = pairGit($repo, ['rev-parse', 'HEAD']);
    $appPath = 'app/Libraries/AutoloadFixture.php';
    $appBytes = '<?php namespace App\Libraries; final class AutoloadFixture {}';
    file_put_contents($repo . '/' . $appPath, $appBytes);
    pairGit($repo, ['add', 'app']);
    pairGit($repo, ['commit', '-m', 'Synthetic new application class']);
    $gitNew = pairGit($repo, ['rev-parse', 'HEAD']);
    $classmap = 'vendor/composer/autoload_classmap.php';
    $staticmap = 'vendor/composer/autoload_static.php';
    $oldMaps = $oldFiles + [$classmap => pairGeneratedMap(false, false), $staticmap => pairGeneratedMap(true, false)];
    $newMaps = array_replace($oldMaps, [$classmap => pairGeneratedMap(false, true),
        $staticmap => pairGeneratedMap(true, true), $appPath => $appBytes]);
    tinyPackage($tmp . '/autoload-base', $gitOld, 7, $oldMaps);
    $makeMap = static fn(string $name, array $files, ?string $commit = null) => tinyPackage($tmp . '/' . $name, $commit ?? $gitNew, 8, $files);
    $checkMap = static fn(string $name, bool $pass, string $reason = '', ?string $commit = null) => verifyPair(
        $tmp . '/autoload-base', $tmp . '/' . $name, 'verify', $pass, $reason, $fixture, $gitOld, $commit ?? $gitNew);
    $makeMap('autoload-exact', $newMaps);
    $checkMap('autoload-exact', true);
    $makeMap('autoload-dependency', array_replace($newMaps, [$staticmap => pairGeneratedMap(true, true, '/app/Libraries/AutoloadFixture.php', '/evil.php')]));
    $checkMap('autoload-dependency', false, 'Protected Composer generated metadata changed outside verified App class rows');
    $makeMap('autoload-divergent', array_replace($newMaps, [$staticmap => pairGeneratedMap(true, false)]));
    $checkMap('autoload-divergent', false, 'Generated Composer App class maps disagree');
    $makeMap('autoload-source-mismatch', array_replace($newMaps, [$appPath => $appBytes . ' // unreviewed bytes']));
    $checkMap('autoload-source-mismatch', false, 'Mapped App member does not match exact Git source');
    $makeMap('autoload-remap', array_replace($newMaps, [$classmap => pairGeneratedMap(false, true, '/app/Libraries/Other.php')]));
    $checkMap('autoload-remap', false, 'Unsafe or duplicate App class mapping');
    $makeMap('autoload-executable', array_replace($newMaps, [$classmap => $newMaps[$classmap] . 'echo 1;']));
    $checkMap('autoload-executable', false, 'Protected Composer generated metadata changed outside verified App class rows');
    $makeMap('autoload-duplicate', array_replace($newMaps, [$classmap => pairGeneratedMap(false, true, '/app/Libraries/AutoloadFixture.php', '/fixture-dependency.php', true)]));
    $checkMap('autoload-duplicate', false, 'Unsafe or duplicate App class mapping');
    // Exact byte hash is necessary but not sufficient: also prove the named
    // class/interface/trait/enum exists in the reviewed source member.
    $wrongClass = '<?php namespace App\Libraries; final class WrongClass {}';
    file_put_contents($repo . '/' . $appPath, $wrongClass);
    pairGit($repo, ['add', 'app']);
    pairGit($repo, ['commit', '-m', 'Synthetic wrong declaration']);
    $gitWrong = pairGit($repo, ['rev-parse', 'HEAD']);
    $makeMap('autoload-wrong-class', array_replace($newMaps, [$appPath => $wrongClass]), $gitWrong);
    $checkMap('autoload-wrong-class', false, 'Mapped Git source does not declare the exact class', $gitWrong);
    echo 'PASS 8 exact generated Composer map controls.', PHP_EOL;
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
