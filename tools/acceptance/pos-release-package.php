<?php

declare(strict_types=1);
require dirname(__DIR__) . '/deployment/PosRelease.php';

$root = sys_get_temp_dir() . '/pos-release-test-' . bin2hex(random_bytes(10));
mkdir($root, 0700);
register_shutdown_function(static function () use ($root): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) {
        if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname()); else unlink($entry->getPathname());
    }
    rmdir($root);
});
function put(string $path, string $content): void { if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true); file_put_contents($path, $content); }
$count = 0;
function check(bool $test, string $name): void { global $count; if (!$test) throw new RuntimeException('FAIL ' . $name); echo 'PASS ' . ++$count . ': ' . $name . PHP_EOL; }
function rejects(callable $fn, string $name): void { try { $fn(); } catch (Throwable) { check(true, $name); return; } check(false, $name); }
function pair(string $path): void {
    $key = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$key || !openssl_pkey_export($key, $private)) throw new RuntimeException('Fixture key failure');
    put($path . '.pem', $private); put($path . '.pub', openssl_pkey_get_details($key)['key']);
}
$src = $root . '/source'; $out = $root . '/output'; $install = $root . '/installation';
mkdir($out); mkdir($install);
pair($root . '/publisher'); pair($root . '/untrusted');
put($install . '/trust/release-public.pem', file_get_contents($root . '/publisher.pub'));
foreach (['app/Config/Paths.php','public/index.php','public/.htaccess','writable/.htaccess','.env.example','vendor/autoload.php','spark','composer.lock','LICENSE','public/resources/js/app.js','public/uploads/.htaccess','writable/uploads/importCustomers.csv'] as $path) put($src . '/' . $path, 'fixture:' . $path);
put($src . '/vendor/composer/installed.php', '<?php return ["root" => ["dev" => false]];');
foreach (['.env','app/.env','public/private.sql','public/uploads/item_pics/customer.png','writable/logs/customer.log','writable/backup/ledger.sql','node_modules/a.js'] as $path) put($src . '/' . $path, 'PRIVATE TEST MARKER');
put($install . '/shared/data-preservation.txt', 'existing fictitious shop data');
$commit = str_repeat('a',40); $result = PosRelease::build($src, '1.0.0', $commit, 1, $out, $root . '/publisher.pem');
check(is_file($result['archive']) && is_file($result['signature']), 'signed release artifacts created');
$verified = PosRelease::verify($result['archive'], $result['manifest'], $result['signature'], $root . '/publisher.pub');
check($verified['verified'] && $verified['files'] === 13, 'all thirteen expected payload files verified');
$manifest = json_decode(file_get_contents($result['manifest']), true, flags: JSON_THROW_ON_ERROR);
check(!isset($manifest['files']['.env']) && !isset($manifest['files']['public/uploads/item_pics/customer.png']) && count($manifest['files']) === 13, 'mutable data, credentials and development files excluded');
rejects(fn() => PosRelease::verify($result['archive'], $result['manifest'], $result['signature'], $root . '/untrusted.pub'), 'untrusted key cannot authorize package');
put($root . '/altered.json', file_get_contents($result['manifest']) . ' ');
rejects(fn() => PosRelease::verify($result['archive'], $root . '/altered.json', $result['signature'], $root . '/publisher.pub'), 'modified manifest rejected');
copy($result['archive'], $root . '/altered.zip'); file_put_contents($root . '/altered.zip', 'x', FILE_APPEND);
rejects(fn() => PosRelease::stage($install, $root . '/altered.zip', $result['manifest'], $result['signature']), 'modified archive rejected before publication');
check(glob($install . '/releases/.staging-*') === [], 'failed staging cleans isolated temporary directory');
$staged = PosRelease::stage($install, $result['archive'], $result['manifest'], $result['signature']);
check(!$staged['active'] && is_file($staged['stage'] . '/public/index.php'), 'verified release staged but never activated');
check(PosRelease::verifyStaged($install, $staged['id'])['verified'], 'inactive candidate rechecked from trusted manifest');
put($staged['stage'] . '/public/extra.php','extra');
rejects(fn()=>PosRelease::verifyStaged($install,$staged['id']),'unexpected staged file rejected');
unlink($staged['stage'] . '/public/extra.php');
put($staged['stage'] . '/public/index.php','modified');
rejects(fn()=>PosRelease::verifyStaged($install,$staged['id']),'tampered staged payload rejected');
put($staged['stage'] . '/public/index.php','fixture:public/index.php');
check(file_get_contents($install . '/shared/data-preservation.txt') === 'existing fictitious shop data', 'shared customer data unchanged');
rejects(fn() => PosRelease::stage($install, $result['archive'], $result['manifest'], $result['signature']), 'existing release cannot be overwritten');
rejects(fn() => PosRelease::build($src, '1.0.0', $commit, 1, $out, $root . '/publisher.pem'), 'artifacts cannot be overwritten');
put($src . '/vendor/composer/installed.php', '<?php return ["root" => ["dev" => true]];');
rejects(fn() => PosRelease::build($src, '1.0.1', $commit, 2, $out, $root . '/publisher.pem'), 'development Composer dependencies rejected');
put($src . '/vendor/composer/installed.php', '<?php return ["root" => ["dev" => false]];');
rejects(fn() => PosRelease::build($src, '../bad', $commit, 2, $out, $root . '/publisher.pem'), 'unsafe release version rejected');
// Construct deliberately signed but malformed manifests to exercise path guards, not only signature rejection.
function malformed(array $manifest, string $path, string $root, string $name): array {
    $manifest['files'][$path] = ['bytes' => 1, 'sha256' => str_repeat('a',64)];
    $raw = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    openssl_sign($raw, $sig, openssl_pkey_get_private(file_get_contents($root . '/publisher.pem')), OPENSSL_ALGO_SHA256);
    put($root . '/' . $name . '.json', $raw); put($root . '/' . $name . '.sig', base64_encode($sig));
    return [$root . '/' . $name . '.json', $root . '/' . $name . '.sig'];
}
foreach (['../outside.php','public/CON.txt','public/index.php:payload','public/INDEX.php','PUBLIC/other.php','public/uploads/new.png','writable/backup/private.sql','public/dir./x.php','public\\evil.php','public/.env'] as $i => $path) {
    [$m,$s] = malformed($manifest,$path,$root,'malformed-'.$i);
    rejects(fn() => PosRelease::verify($result['archive'],$m,$s,$root . '/publisher.pub'), 'signed invalid path refused: ' . $path);
}
check(!file_exists($install . '/outside.php') && !file_exists($install . '/active.json'), 'no traversal or activation side effects');
echo "Release package acceptance: $count checks passed.\n";
