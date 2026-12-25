<?php

declare(strict_types=1);

/** Offline release packaging and staging. No framework, database or service access. */
final class PosRelease
{
    private const MAX_FILES = 30000;
    private const MAX_BYTES = 1024 * 1024 * 1024;
    private const MAX_MANIFEST = 16 * 1024 * 1024;
    private const REQUIRED = ['app/Config/Paths.php', 'public/index.php', 'public/.htaccess', 'public/uploads/.htaccess', 'writable/.htaccess', 'writable/uploads/importCustomers.csv', '.env.example', 'vendor/autoload.php', 'vendor/composer/installed.php', 'spark', 'composer.lock', 'LICENSE'];
    private const ROOT_FILES = ['spark', 'composer.json', 'composer.lock', 'LICENSE', '.env.example'];
    private const TEMPLATE_FILES = ['writable/.htaccess', 'writable/index.html', 'writable/cache/.htaccess', 'writable/cache/index.html', 'writable/logs/index.html', 'writable/session/index.html', 'writable/backup/index.html', 'writable/debugbar/index.html', 'writable/uploads/index.html', 'writable/uploads/importCustomers.csv', 'writable/uploads/item_pics/.gitkeep', 'public/uploads/.htaccess', 'public/uploads/.gitignore', 'public/uploads/item_pics/.gitignore'];

    private static function fail(string $message): never { throw new RuntimeException($message); }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }

    private static function version(string $version, string $commit, int $sequence): string
    {
        if (!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?\z/D', $version)
            || strlen($version) > 64 || !preg_match('/\A[a-f0-9]{40}\z/D', $commit) || $sequence < 1) {
            self::fail('Invalid release version, source commit or sequence.');
        }
        return $version . '-' . $commit;
    }

    /** Treat names as Windows paths even on a Linux build or test host. */
    private static function validatePath(string $path): void
    {
        if ($path === '' || strlen($path) > 240 || !preg_match('//u', $path) || preg_match('/[<>:"\\\\|?*\x00-\x1f\x7f]/', $path)) {
            self::fail('Unsafe package path.');
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || preg_match('/[. ]$/', $part)
                || preg_match('/\A(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:\.|$)/iu', $part)) {
                self::fail('Unsafe package path component.');
            }
        }
    }

    private static function allowed(string $path): bool
    {
        if (in_array($path, self::ROOT_FILES, true) || in_array($path, self::TEMPLATE_FILES, true)) {
            return true;
        }
        if (preg_match('~(?:^|/)(?:\.env(?:\.|$)|\.git(?:/|$)|\.DS_Store$|Thumbs\.db$)~i', $path)) {
            return false;
        }
        if (str_starts_with($path, 'public/uploads/') || str_starts_with($path, 'writable/')) {
            return false;
        }
        if (str_starts_with($path, 'public/') && preg_match('/\.(?:sql|log|bak|backup|dump|sqlite3?|pem|key|pfx|p12|zip|tgz|gz|tar|7z|rar)$/i', $path)) {
            return false;
        }
        return preg_match('~\A(?:app|public|vendor)/~D', $path) === 1;
    }

    private static function safeTree(string $root, string $path): string
    {
        $result = $root;
        foreach (explode('/', $path) as $name) {
            $result .= DIRECTORY_SEPARATOR . $name;
            if (is_link($result)) self::fail('Symbolic links are not allowed in a release payload.');
        }
        $resolved = realpath($result);
        if ($resolved === false || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) || !is_file($resolved)) {
            self::fail('Missing or out-of-root package input.');
        }
        return $resolved;
    }

    /** Reject case collisions (including directory components) and file/directory conflicts. */
    private static function pathSet(array $paths): void
    {
        $seen = [];
        foreach ($paths as $path) {
            if (!is_string($path)) self::fail('Invalid package filename.');
            self::validatePath($path);
            if (!self::allowed($path)) self::fail('Package contains a forbidden path.');
            $prefix = '';
            $parts = explode('/', $path);
            foreach ($parts as $index => $part) {
                $prefix = $prefix === '' ? $part : $prefix . '/' . $part;
                $lower = mb_strtolower($prefix, 'UTF-8');
                $file = $index === count($parts) - 1;
                if (isset($seen[$lower]) && ($seen[$lower][0] !== $prefix || $seen[$lower][1] || $file)) {
                    self::fail('Duplicate or case-conflicting package path.');
                }
                $seen[$lower] = [$prefix, $file];
            }
        }
        foreach (self::REQUIRED as $required) {
            if (!in_array($required, $paths, true)) self::fail('Missing required application file: ' . $required);
        }
        if (!array_filter($paths, static fn($p) => str_starts_with($p, 'public/resources/js/') && str_ends_with($p, '.js'))) {
            self::fail('Built frontend resources are missing.');
        }
    }

    private static function readBounded(string $path, int $max): string
    {
        if (!is_file($path) || is_link($path) || ($size = filesize($path)) === false || $size < 1 || $size > $max) {
            self::fail('Missing, unsafe or oversized release metadata.');
        }
        $data = file_get_contents($path);
        if ($data === false || strlen($data) !== $size) self::fail('Cannot read release metadata.');
        return $data;
    }

    private static function key(string $path, bool $private): OpenSSLAsymmetricKey
    {
        $pem = self::readBounded($path, 65536);
        $passphrase = $private ? (getenv('POS_RELEASE_KEY_PASSPHRASE') ?: '') : '';
        $key = $private ? openssl_pkey_get_private($pem, $passphrase) : openssl_pkey_get_public($pem);
        if ($key === false) self::fail('Invalid release signing key.');
        $details = openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 3072) {
            self::fail('Release signing requires an RSA key of at least 3072 bits.');
        }
        return $key;
    }

    private static function digest(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if ($hash === false) self::fail('Cannot hash release file.');
        return $hash;
    }

    /** Build from an already compiled, no-dev source tree; never copy customer data. */
    public static function build(string $source, string $version, string $commit, int $sequence, string $output, string $privateKey): array
    {
        return self::buildInternal($source, $version, $commit, $sequence, $output, $privateKey, null);
    }

    /** No key material on the compiler: the separate publisher signs the bound metadata. */
    public static function buildUnsigned(string $source, string $version, string $commit, int $sequence, string $output, int $epoch): array
    {
        if ($epoch < 315532800 || $epoch > 2147483647) self::fail('Invalid reproducible build epoch.');
        return self::buildInternal($source, $version, $commit, $sequence, $output, null, $epoch);
    }

    private static function buildInternal(string $source, string $version, string $commit, int $sequence, string $output, ?string $privateKey, ?int $epoch): array
    {
        $id = self::version($version, $commit, $sequence);
        $source = realpath($source) ?: self::fail('Build source does not exist.');
        $out = realpath($output) ?: self::fail('Output directory must already exist.');
        if ($out === $source || str_starts_with($out, $source . DIRECTORY_SEPARATOR)) self::fail('Output must be outside the source tree.');
        $key = $privateKey === null ? null : self::key($privateKey, true);
        if ($key !== null) {
            $installed = require self::safeTree($source, 'vendor/composer/installed.php');
            if (!is_array($installed) || ($installed['root']['dev'] ?? true) !== false) self::fail('Install Composer dependencies with --no-dev before packaging.');
        } else {
            $installed = json_decode(self::readBounded(self::safeTree($source, 'vendor/composer/installed.json'), self::MAX_MANIFEST), true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($installed) || ($installed['dev'] ?? true) !== false) self::fail('Install Composer dependencies with --no-dev before packaging.');
        }
        $paths = [];
        foreach (['app', 'public', 'vendor'] as $directory) {
            $base = $source . DIRECTORY_SEPARATOR . $directory;
            if (!is_dir($base) || is_link($base)) self::fail('Invalid source directory.');
            $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iter as $entry) {
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($source) + 1));
                if ($entry->isLink() && self::allowed($relative)) self::fail('Symbolic links are forbidden in payload.');
                if (!$entry->isFile() || !self::allowed($relative)) continue;
                $paths[$relative] = true;
            }
        }
        foreach (array_merge(self::ROOT_FILES, self::TEMPLATE_FILES) as $path) {
            if (is_file($source . '/' . $path)) $paths[$path] = true;
        }
        $paths = array_keys($paths);
        sort($paths, SORT_STRING);
        if (count($paths) > self::MAX_FILES) self::fail('Too many package files.');
        self::pathSet($paths);
        $published = $out . DIRECTORY_SEPARATOR . $id;
        if (file_exists($published) || is_link($published)) self::fail('Release output already exists; choose a new version or output directory.');
        $archive = $published . DIRECTORY_SEPARATOR . 'release.zip';
        $manifestPath = $published . DIRECTORY_SEPARATOR . 'manifest.json';
        $signaturePath = $published . DIRECTORY_SEPARATOR . 'manifest.sig';
        $tmp = $out . DIRECTORY_SEPARATOR . '.building-' . bin2hex(random_bytes(10));
        if (!mkdir($tmp, 0700)) self::fail('Cannot create build staging directory.');
        $zip = new ZipArchive();
        if ($zip->open($tmp . '/release.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) self::fail('Cannot create package.');
        $files = []; $total = 0; $zipOpen = true;
        try {
            foreach ($paths as $path) {
                $file = self::safeTree($source, $path);
                if ($epoch !== null) self::auditApplicationFile($path, $file);
                $size = filesize($file);
                if ($size === false || ($total += $size) > self::MAX_BYTES) self::fail('Package size limit exceeded.');
                $files[$path] = ['bytes' => $size, 'sha256' => self::digest($file)];
                if (!$zip->addFile($file, $path) || !$zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, 0100644 << 16)) self::fail('Cannot add release file.');
                if ($epoch !== null && (!$zip->setMtimeName($path, $epoch) || !$zip->setCompressionName($path, ZipArchive::CM_DEFLATE, 6))) self::fail('Cannot normalize archive entry.');
            }
            if (!$zip->close()) self::fail('Cannot finalize package.');
            $zipOpen = false;
            $manifest = ['format' => 1, 'id' => $id, 'version' => $version, 'commit' => $commit, 'sequence' => $sequence, 'created_utc' => gmdate('c', $epoch ?? time()), 'archive_bytes' => filesize($tmp . '/release.zip'), 'archive_sha256' => self::digest($tmp . '/release.zip'), 'files' => $files];
            $json = self::json($manifest);
            if (strlen($json) > self::MAX_MANIFEST) self::fail('Oversized file manifest.');
            if (file_put_contents($tmp . '/manifest.json', $json) !== strlen($json)) self::fail('Cannot write file manifest.');
            if ($key !== null && (!openssl_sign($json, $signature, $key, OPENSSL_ALGO_SHA256) || file_put_contents($tmp . '/manifest.sig', base64_encode($signature)) === false)) self::fail('Cannot sign release manifest.');
            // Detect changed source bytes, duplicate entries or corrupt zips before publication.
            self::checkArchive($tmp . '/release.zip', $manifest, null);
            // Publish ZIP and both metadata files as a single directory rename.
            // An interrupted build never advertises a partial release.
            if (file_exists($published) || is_link($published) || !rename($tmp, $published)) self::fail('Failed to publish complete release directory.');
            return ['id' => $id, 'archive' => $archive, 'manifest' => $manifestPath, 'signature' => $key === null ? null : $signaturePath, 'files' => count($files)];
        } finally {
            if ($zipOpen) $zip->close();
            self::removeTree($tmp);
        }
    }

    /** Defense in depth: clean trusted checkout + allowlist + conservative secret scan.
     * This is not a substitute for reviewed source or publisher security approval.
     */
    private static function auditApplicationPath(string $path): void
    {
        if (preg_match('~(?:^|/)(?:credentials(?:[._-]|$)|secrets?(?:[._-]|$)|id_rsa(?:[._-]|$)|auth\.json$)~i', $path)
            || preg_match('/\.(?:pem|key|pfx|p12|kdbx|sqlite3?|log|bak|backup|dump|exe|dll|msi)$/i', $path)
            || (preg_match('/\.sql$/i', $path) && !str_starts_with($path, 'app/Database/Migrations/sqlscripts/'))) {
            self::fail('Forbidden sensitive or runtime file in application payload: ' . $path);
        }
    }

    private static function auditApplicationChunk(string $path, string $window): void
    {
        if (preg_match('/-----BEGIN (?:[A-Z0-9 ]+ )?PRIVATE KEY-----|(?<![A-Za-z0-9_])(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{60,}|(?:AKIA|ASIA)[A-Z0-9]{16})(?![A-Za-z0-9_])/', $window)) {
            self::fail('Potential private signing key or access token found in application payload: ' . $path);
        }
    }

    private static function auditApplicationFile(string $path, string $file): void
    {
        self::auditApplicationPath($path);
        // Stream binary and text alike; overlap catches a token crossing a chunk.
        $stream = fopen($file, 'rb');
        if (!$stream) self::fail('Cannot scan application input.');
        $tail = '';
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && !feof($stream))) self::fail('Cannot scan application input.');
                $window = $tail . $chunk;
                self::auditApplicationChunk($path, $window);
                $tail = substr($window, -512);
            }
        } finally { fclose($stream); }
    }

    /** Compiler/publisher integrity inspection only, never authorization. */
    public static function inspectUnsignedApplication(string $archive, string $manifestPath): array
    {
        $raw = self::readBounded($manifestPath, self::MAX_MANIFEST);
        $manifest = self::decodeManifest($raw);
        if (self::json($manifest) !== $raw) self::fail('Noncanonical application file manifest.');
        self::checkArchive($archive, $manifest, null, true);
        return $manifest;
    }

    private static function manifest(string $manifestPath, string $signaturePath, string $publicKey, ?string &$raw = null, ?string &$encodedSignature = null): array
    {
        $raw = self::readBounded($manifestPath, self::MAX_MANIFEST);
        $encodedSignature = self::readBounded($signaturePath, 16384);
        $signature = base64_decode(trim($encodedSignature), true);
        if ($signature === false || openssl_verify($raw, $signature, self::key($publicKey, false), OPENSSL_ALGO_SHA256) !== 1) self::fail('Release signature is not valid for the trusted key.');
        return self::decodeManifest($raw);
    }

    private static function decodeManifest(string $raw): array
    {
        $manifest = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== 1 || !is_string($manifest['id'] ?? null) || !is_string($manifest['version'] ?? null)
            || !is_string($manifest['commit'] ?? null) || !is_int($manifest['sequence'] ?? null)
            || $manifest['id'] !== self::version($manifest['version'], $manifest['commit'], $manifest['sequence'])
            || !is_int($manifest['archive_bytes'] ?? null) || $manifest['archive_bytes'] < 1 || $manifest['archive_bytes'] > self::MAX_BYTES
            || !is_string($manifest['archive_sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $manifest['archive_sha256'])
            || !is_array($manifest['files'] ?? null) || count($manifest['files']) > self::MAX_FILES) self::fail('Malformed release manifest.');
        self::pathSet(array_keys($manifest['files']));
        $total = 0;
        foreach ($manifest['files'] as $entry) {
            if (!is_array($entry) || !is_int($entry['bytes'] ?? null) || $entry['bytes'] < 0 || ($total += $entry['bytes']) > self::MAX_BYTES
                || !is_string($entry['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $entry['sha256'])) self::fail('Malformed release file metadata.');
        }
        return $manifest;
    }

    private static function checkArchive(string $archive, array $manifest, ?string $destination, bool $strict = false): void
    {
        if (!is_file($archive) || is_link($archive) || filesize($archive) !== $manifest['archive_bytes'] || !hash_equals($manifest['archive_sha256'], self::digest($archive))) self::fail('Release archive checksum does not match the signed manifest.');
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY) !== true) self::fail('Invalid ZIP archive.');
        try {
            if ($zip->numFiles !== count($manifest['files'])) self::fail('Unexpected ZIP entry count.');
            $seen = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $path = $stat['name'] ?? '';
                self::validatePath($path);
                if ($strict) self::auditApplicationPath($path);
                if (isset($seen[$path]) || !isset($manifest['files'][$path])) self::fail('Duplicate or unsigned ZIP entry.');
                $seen[$path] = true;
                $entry = $manifest['files'][$path];
                if ($stat['size'] !== $entry['bytes'] || !empty($stat['encryption_method'])) self::fail('Unexpected ZIP size or encryption.');
                if (!$zip->getExternalAttributesIndex($i, $os, $attributes)) self::fail('Cannot inspect ZIP entry.');
                if ($os === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) !== 0100000) self::fail('ZIP contains non-regular file.');
                $input = $zip->getStream($path);
                if ($input === false) self::fail('Cannot read ZIP entry.');
                $output = null;
                try {
                    if ($destination !== null) {
                        $target = $destination . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
                        $parent = dirname($target);
                        if (!is_dir($parent) && !mkdir($parent, 0700, true)) self::fail('Cannot create staged directory.');
                        $output = fopen($target, 'xb');
                        if ($output === false) self::fail('Cannot create staged file.');
                    }
                    $context = hash_init('sha256'); $bytes = 0; $tail = '';
                    while (!feof($input)) {
                        $chunk = fread($input, 65536);
                        if ($chunk === false || ($chunk === '' && !feof($input))) self::fail('Cannot read ZIP payload.');
                        $bytes += strlen($chunk);
                        if ($bytes > $entry['bytes']) self::fail('ZIP expanded size mismatch.');
                        hash_update($context, $chunk);
                        if ($strict) { $window = $tail . $chunk; self::auditApplicationChunk($path, $window); $tail = substr($window, -512); }
                        if (is_resource($output) && fwrite($output, $chunk) !== strlen($chunk)) self::fail('Cannot write staged payload.');
                    }
                    if ($bytes !== $entry['bytes'] || !hash_equals($entry['sha256'], hash_final($context))) self::fail('ZIP file hash mismatch.');
                } finally {
                    fclose($input);
                    if (is_resource($output)) fclose($output);
                }
            }
        } finally { $zip->close(); }
    }

    public static function verify(string $archive, string $manifest, string $signature, string $publicKey): array
    {
        $verified = self::manifest($manifest, $signature, $publicKey);
        self::checkArchive($archive, $verified, null);
        return ['id' => $verified['id'], 'sequence' => $verified['sequence'], 'files' => count($verified['files']), 'verified' => true];
    }

    /**
     * Read-only archive verification for an application package whose v2
     * authorization has already been established by PosUpdateTrust.
     * This method alone does not confer signature trust or activate a release.
     */
    private static function boundManifest(string $manifestPath, array $authorized, ?string &$raw = null): array
    {
        if (($authorized['package_type'] ?? null) !== 'application') self::fail('Only application payload format is supported by this verifier.');
        $raw = self::readBounded($manifestPath, self::MAX_MANIFEST);
        if (!is_string($authorized['file_manifest_sha256'] ?? null) || !hash_equals($authorized['file_manifest_sha256'], hash('sha256', $raw))) self::fail('Application file manifest is not bound to signed metadata.');
        $manifest = self::decodeManifest($raw);
        // The existing producer emits this exact representation. Reject
        // duplicate JSON keys or alternate encodings on the new trust path.
        if (self::json($manifest) !== $raw) self::fail('Noncanonical application file manifest.');
        if ($manifest['id'] !== ($authorized['release_id'] ?? null)
            || $manifest['version'] !== ($authorized['version'] ?? null)
            || $manifest['commit'] !== ($authorized['source_commit'] ?? null)
            || $manifest['sequence'] !== ($authorized['sequence'] ?? null)
            || $manifest['archive_bytes'] !== ($authorized['archive_bytes'] ?? null)
            || $manifest['archive_sha256'] !== ($authorized['archive_sha256'] ?? null)) self::fail('Application archive does not match authorized release identity.');
        return $manifest;
    }

    /** Signed manifest-only size inventory. No payload download or activation. */
    public static function boundApplicationSize(string $manifestPath, array $authorized): array
    {
        $manifest = self::boundManifest($manifestPath, $authorized);
        foreach (array_keys($manifest['files']) as $path) self::auditApplicationPath($path);
        return ['expanded_bytes' => array_sum(array_column($manifest['files'], 'bytes')), 'file_count' => count($manifest['files'])];
    }

    public static function verifyBoundApplication(string $archive, string $manifestPath, array $authorized, bool $strict = false): array
    {
        $manifest = self::boundManifest($manifestPath, $authorized);
        self::checkArchive($archive, $manifest, null, $strict);
        return ['id' => $manifest['id'], 'sequence' => $manifest['sequence'], 'files' => count($manifest['files']), 'verified' => true];
    }

    /**
     * Internal trust-store adapter. Only call after current signed catalog and
     * package authorization under the protected trust lock. Dedicated staging
     * directory MUST be admin-owned, not releases/, public/ or shared data.
     * No v1 marker: old activation code cannot treat this as a v1 release.
     */
    public static function stageBoundApplication(string $staging, string $archive, string $manifestPath, array $authorized, string $packageRaw): array
    {
        $manifest = self::boundManifest($manifestPath, $authorized, $raw);
        if (!is_dir($staging) || is_link($staging) || ($base = realpath($staging)) === false) self::fail('Protected staging directory required.');
        $target = $base . DIRECTORY_SEPARATOR . $manifest['id'];
        $tmp = $base . DIRECTORY_SEPARATOR . '.staging-' . bin2hex(random_bytes(10));
        if (file_exists($target) || is_link($target)) self::fail('Candidate already exists; never overwritten.');
        if (!mkdir($tmp, 0700)) self::fail('Cannot create protected candidate staging directory.');
        try {
            self::checkArchive($archive, $manifest, $tmp, true);
            if (file_put_contents($tmp . '/.pos-file-manifest.json', $raw) !== strlen($raw)
                || file_put_contents($tmp . '/.pos-package-envelope.json', $packageRaw) !== strlen($packageRaw)) self::fail('Cannot record candidate integrity metadata.');
            self::verifyBoundCandidate($tmp, $authorized, $packageRaw);
            if (file_exists($target) || is_link($target) || !rename($tmp, $target)) self::fail('Cannot publish complete inactive candidate.');
            return ['id' => $manifest['id'], 'sequence' => $manifest['sequence'], 'files' => count($manifest['files']), 'stage' => $target, 'active' => false];
        } finally { self::removeTree($tmp); }
    }

    /** Exact tree recheck for future apply, against the CURRENT trusted envelope. */
    public static function verifyBoundCandidate(string $candidate, array $authorized, string $packageRaw): array
    {
        if (!is_dir($candidate) || is_link($candidate) || ($root = realpath($candidate)) === false) self::fail('Missing or unsafe candidate.');
        if (!hash_equals($packageRaw, self::readBounded($root . '/.pos-package-envelope.json', self::MAX_MANIFEST))) self::fail('Staged envelope differs from authorized package.');
        $m = self::boundManifest($root . '/.pos-file-manifest.json', $authorized);
        $seen = [];
        $dirs = [];
        foreach (array_keys($m['files']) as $path) {
            $parent = dirname($path);
            while ($parent !== '.') { $dirs[$parent] = true; $parent = dirname($parent); }
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $entry) {
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
            if ($entry->isLink()) self::fail('Unexpected link in candidate.');
            if ($entry->isDir()) { if (!isset($dirs[$path]) || realpath($entry->getPathname()) !== $entry->getPathname()) self::fail('Unexpected candidate directory.'); continue; }
            if (!$entry->isFile()) self::fail('Unexpected candidate entry.');
            if (in_array($path, ['.pos-file-manifest.json', '.pos-package-envelope.json'], true)) continue;
            if (!isset($m['files'][$path])) self::fail('Unexpected candidate file.');
            $file = self::safeTree($root, $path);
            clearstatcache(true, $file);
            if (filesize($file) !== $m['files'][$path]['bytes'] || !hash_equals($m['files'][$path]['sha256'], self::digest($file))) self::fail('Candidate file digest mismatch.');
            $seen[$path] = true;
        }
        if (count($seen) !== count($m['files'])) self::fail('Missing candidate files.');
        return ['id' => $m['id'], 'sequence' => $m['sequence'], 'files' => count($seen), 'verified' => true, 'active' => false];
    }

    /** Stage ONLY, without activating a release or touching any shared shop data. */
    public static function stage(string $root, string $archive, string $manifestPath, string $signature): array
    {
        $root = realpath($root) ?: self::fail('Installation root does not exist.');
        $publicKey = self::safeTree($root, 'trust/release-public.pem');
        $manifest = self::manifest($manifestPath, $signature, $publicKey, $raw, $encodedSignature);
        $releases = $root . DIRECTORY_SEPARATOR . 'releases';
        if (is_link($releases) || (!is_dir($releases) && !mkdir($releases, 0700))) self::fail('Unsafe release directory.');
        $lockPath = $releases . DIRECTORY_SEPARATOR . '.stage.lock';
        if (is_link($lockPath)) self::fail('Unsafe staging lock.');
        $lock = fopen($lockPath, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) self::fail('Another release staging operation is running.');
        $target = $releases . DIRECTORY_SEPARATOR . $manifest['id'];
        $tmp = $releases . DIRECTORY_SEPARATOR . '.staging-' . bin2hex(random_bytes(10));
        try {
            if (file_exists($target) || is_link($target)) self::fail('Release already exists; it will not be overwritten.');
            if (!mkdir($tmp, 0700)) self::fail('Cannot create stage directory.');
            self::checkArchive($archive, $manifest, $tmp);
            // Marker is never served from public/ and records a verified, non-active payload.
            if (file_put_contents($tmp . '/.release-manifest.json', $raw) === false
                || file_put_contents($tmp . '/.release-manifest.sig', $encodedSignature) === false) self::fail('Cannot record staged integrity metadata.');
            if (!rename($tmp, $target)) self::fail('Cannot install staged release.');
            return ['id' => $manifest['id'], 'sequence' => $manifest['sequence'], 'stage' => $target, 'active' => false];
        } finally {
            self::removeTree($tmp);
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    /** Recheck an inactive candidate immediately before the maintenance adapter uses it. */
    public static function verifyStaged(string $root, string $id): array
    {
        if (!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}\z/D', $id) || strlen($id) > 105) self::fail('Invalid staged release ID.');
        $root = realpath($root) ?: self::fail('Installation root does not exist.');
        $publicKey = self::safeTree($root, 'trust/release-public.pem');
        $release = $root . DIRECTORY_SEPARATOR . 'releases' . DIRECTORY_SEPARATOR . $id;
        if (is_link($root . DIRECTORY_SEPARATOR . 'releases') || is_link($release) || !is_dir($release)) self::fail('Unsafe staged release directory.');
        $manifest = self::manifest($release . '/.release-manifest.json', $release . '/.release-manifest.sig', $publicKey);
        if ($manifest['id'] !== $id) self::fail('Staged release identity mismatch.');
        $seen = [];
        $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($release, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iter as $entry) {
            if ($entry->isLink()) self::fail('Unexpected link in staged release.');
            if (!$entry->isFile()) continue;
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($release) + 1));
            if (in_array($path, ['.release-manifest.json', '.release-manifest.sig'], true)) continue;
            if (!isset($manifest['files'][$path])) self::fail('Unexpected file in staged release.');
            $file = self::safeTree($release, $path);
            $expected = $manifest['files'][$path];
            if (filesize($file) !== $expected['bytes'] || !hash_equals($expected['sha256'], self::digest($file))) self::fail('Staged file checksum mismatch.');
            $seen[$path] = true;
        }
        if (count($seen) !== count($manifest['files'])) self::fail('Staged release file missing.');
        return ['id' => $id, 'sequence' => $manifest['sequence'], 'files' => count($seen), 'verified' => true];
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) return;
        $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iter as $entry) {
            if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($path);
    }
}

