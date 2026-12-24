<?php

declare(strict_types=1);

/**
 * POS signed update metadata v1. Pure verifier, no network, DB, activation,
 * key generation, or file extraction. Not a TUF implementation.
 */
final class PosUpdateTrust
{
    public const MAX_ENVELOPE = 4 * 1024 * 1024;
    private const MAX_ARCHIVE = 1024 * 1024 * 1024;
    private const CLOCK_SKEW = 300;
    private const PREFIX = "POS-UPDATE-METADATA-v1\n";
    private const DOMAINS = ['lab', 'beta', 'stable'];
    private const TYPES = ['application', 'manager', 'runtime', 'installer'];
    private const RUNTIMES = ['apache', 'mariadb', 'php', 'vc'];

    private static function fail(string $reason): never
    {
        throw new RuntimeException($reason);
    }

    private static function object(array $value, array $expected, string $label): void
    {
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($keys !== $expected) {
            self::fail('Unexpected fields in ' . $label . '.');
        }
    }

    private static function nested(mixed $value, string $label): array
    {
        if (!is_array($value) || array_is_list($value)) {
            self::fail('Invalid object: ' . $label);
        }
        return $value;
    }

    private static function listValue(mixed $value, int $min, int $max, string $label): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > $max) {
            self::fail('Invalid list: ' . $label);
        }
        return $value;
    }

    private static function integer(mixed $value, int $min, int $max, string $label): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            self::fail('Invalid integer: ' . $label);
        }
        return $value;
    }

    private static function hashValue(mixed $value, string $label): string
    {
        if (!is_string($value) || !preg_match('/\A[a-f0-9]{64}\z/D', $value)) {
            self::fail('Invalid SHA-256: ' . $label);
        }
        return $value;
    }

    private static function oneOf(mixed $value, array $choices, string $label): string
    {
        if (!is_string($value) || !in_array($value, $choices, true)) {
            self::fail('Unsupported ' . $label . '.');
        }
        return $value;
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                foreach (array_keys($value) as $key) {
                    if (!is_string($key) || !preg_match('/\A[a-zA-Z0-9_.-]+\z/D', $key)) {
                        self::fail('Invalid metadata object key.');
                    }
                }
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $item) {
                $value[$key] = self::normalize($item);
            }
            return $value;
        }
        if (!is_string($value) && !is_int($value) && !is_bool($value) && $value !== null) {
            self::fail('Unsupported metadata value; floating point is prohibited.');
        }
        return $value;
    }

    public static function canonical(array $value): string
    {
        return json_encode(self::normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function decodeCanonical(string $bytes, int $max = self::MAX_ENVELOPE): array
    {
        if ($bytes === '' || strlen($bytes) > $max) {
            self::fail('Metadata size outside allowed limits.');
        }
        $value = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        // Exact canonical re-encoding excludes duplicate keys, floats,
        // ambiguous key ordering, noncanonical escaping and trailing bytes.
        if (!is_array($value) || array_is_list($value) || self::canonical($value) !== $bytes) {
            self::fail('Noncanonical metadata.');
        }
        return $value;
    }

    public static function read(string $path, int $max = self::MAX_ENVELOPE): string
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || ($size = filesize($path)) === false || $size < 1 || $size > $max) {
            self::fail('Missing, unsafe or oversized metadata file.');
        }
        $bytes = file_get_contents($path, false, null, 0, $max + 1);
        if ($bytes === false || strlen($bytes) !== $size) {
            self::fail('Metadata read failed.');
        }
        return $bytes;
    }

    private static function rsa(OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || $details['type'] !== OPENSSL_KEYTYPE_RSA || !in_array($details['bits'], [3072, 4096], true)) {
            self::fail('Only RSA keys of 3072 or 4096 bits are accepted.');
        }
        return $details;
    }

    public static function publicKeyId(string $pem): string
    {
        if (strlen($pem) > 8192 || !str_starts_with($pem, '-----BEGIN PUBLIC KEY-----')) {
            self::fail('Expected a public SubjectPublicKeyInfo PEM, not a private key or certificate.');
        }
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            self::fail('Invalid publisher public key.');
        }
        $details = self::rsa($key);
        // Reject concatenated trailing PEM blocks (including private keys).
        if (trim(str_replace(["\r\n", "\r"], "\n", $pem)) !== trim($details['key'])) {
            self::fail('Public key PEM contains unexpected extra material.');
        }
        // OpenSSL emits normalized SubjectPublicKeyInfo PEM, independent of
        // the original newline convention. Keys cannot acquire multiple IDs.
        return hash('sha256', $details['key']);
    }

    private static function envelope(string $raw): array
    {
        $value = self::decodeCanonical($raw);
        self::object($value, ['payload', 'signatures'], 'envelope');
        $payload = $value['payload'];
        if (!is_string($payload) || strlen($payload) > self::MAX_ENVELOPE) {
            self::fail('Invalid signed payload.');
        }
        $bytes = base64_decode($payload, true);
        if ($bytes === false || base64_encode($bytes) !== $payload) {
            self::fail('Invalid payload base64.');
        }
        $metadata = self::decodeCanonical($bytes);
        $signatures = [];
        foreach (self::listValue($value['signatures'], 1, 24, 'signatures') as $signature) {
            $signature = self::nested($signature, 'signature');
            self::object($signature, ['alg', 'key_id', 'sig'], 'signature');
            $id = self::hashValue($signature['key_id'], 'signature key');
            if ($signature['alg'] !== 'rsa-pkcs1-sha256' || isset($signatures[$id]) || !is_string($signature['sig']) || strlen($signature['sig']) > 1024) {
                self::fail('Repeated key or unsupported signature.');
            }
            $sig = base64_decode($signature['sig'], true);
            if ($sig === false || base64_encode($sig) !== $signature['sig'] || strlen($sig) < 384 || strlen($sig) > 512) {
                self::fail('Invalid RSA signature bytes.');
            }
            $signatures[$id] = $sig;
        }
        return ['metadata' => $metadata, 'bytes' => $bytes, 'signatures' => $signatures, 'raw' => $value];
    }

    /** Offline signer: never exports private keys. Each signer contributes once. */
    public static function sign(array $metadata, OpenSSLAsymmetricKey $key, ?string $previousEnvelope = null): string
    {
        $bytes = self::canonical($metadata);
        $id = self::publicKeyId(self::rsa($key)['key']);
        $entries = [];
        if ($previousEnvelope !== null) {
            $previous = self::envelope($previousEnvelope);
            if ($previous['bytes'] !== $bytes || isset($previous['signatures'][$id])) {
                self::fail('Cannot co-sign different metadata or repeat a signer.');
            }
            $entries = $previous['raw']['signatures'];
        }
        if (!openssl_sign(self::PREFIX . $bytes, $sig, $key, OPENSSL_ALGO_SHA256)) {
            self::fail('Metadata signing failed.');
        }
        $entries[] = ['alg' => 'rsa-pkcs1-sha256', 'key_id' => $id, 'sig' => base64_encode($sig)];
        usort($entries, static fn (array $a, array $b): int => strcmp($a['key_id'], $b['key_id']));
        $raw = self::canonical(['payload' => base64_encode($bytes), 'signatures' => $entries]);
        self::envelope($raw);
        return $raw;
    }

    public static function payload(string $raw): array
    {
        // For co-signing and inspection ONLY. Does not confer trust.
        return self::envelope($raw)['metadata'];
    }

    private static function common(array $metadata, string $kind, string $domain, int $now, int $ttl, bool $allowExpired = false): void
    {
        if ($metadata['format'] !== 1 || $metadata['product'] !== 'pos' || $metadata['kind'] !== $kind || $metadata['domain'] !== $domain) {
            self::fail('Wrong metadata format, product, kind or trust domain.');
        }
        self::oneOf($domain, self::DOMAINS, 'trust domain');
        $issued = self::integer($metadata['issued_at'], 1, PHP_INT_MAX - self::CLOCK_SKEW, 'issued time');
        $expires = self::integer($metadata['expires_at'], 2, PHP_INT_MAX - self::CLOCK_SKEW, 'expiry');
        if ($expires <= $issued || $expires - $issued > $ttl || $issued > $now + self::CLOCK_SKEW || (!$allowExpired && $expires <= $now)) {
            self::fail('Expired, future-dated or out-of-policy metadata.');
        }
    }

    private static function root(string $raw, string $domain, int $now, bool $allowExpired = false): array
    {
        $envelope = self::envelope($raw);
        $m = $envelope['metadata'];
        self::object($m, ['format','kind','product','domain','version','issued_at','expires_at','keys','roles'], 'root');
        self::common($m, 'root', $domain, $now, 366 * 86400, $allowExpired);
        self::integer($m['version'], 1, 2147483647, 'root version');
        $keys = [];
        foreach (self::listValue($m['keys'], 3, 12, 'public keys') as $entry) {
            $entry = self::nested($entry, 'public key');
            self::object($entry, ['id','pem'], 'public key');
            $id = self::hashValue($entry['id'], 'key id');
            if (!is_string($entry['pem']) || isset($keys[$id]) || self::publicKeyId($entry['pem']) !== $id) {
                self::fail('Wrong or duplicate public key identity.');
            }
            $keys[$id] = $entry['pem'];
        }
        $roles = self::nested($m['roles'], 'roles');
        self::object($roles, ['root','catalog','package'], 'roles');
        $assigned = [];
        foreach ($roles as $name => $role) {
            $role = self::nested($role, $name);
            self::object($role, ['keyids','threshold'], 'role');
            $ids = self::listValue($role['keyids'], 1, 12, 'role keys');
            $min = $name === 'root' && $domain === 'stable' ? 2 : 1;
            self::integer($role['threshold'], $min, count($ids), 'role threshold');
            foreach ($ids as $id) {
                self::hashValue($id, 'role key');
                if (!isset($keys[$id]) || isset($assigned[$id])) {
                    self::fail('Unrecognized, repeated or cross-role key.');
                }
                $assigned[$id] = true;
            }
        }
        if (count($assigned) !== count($keys)) {
            self::fail('Unused root key.');
        }
        $envelope['keys'] = $keys;
        $envelope['roles'] = $roles;
        return $envelope;
    }

    private static function requireRole(array $signed, array $root, string $role, bool $strict = true): void
    {
        $allowed = $root['roles'][$role]['keyids'];
        $valid = 0;
        foreach ($signed['signatures'] as $id => $sig) {
            if (!in_array($id, $allowed, true)) {
                if ($strict) self::fail('Signature does not belong to the expected role.');
                continue;
            }
            if (openssl_verify(self::PREFIX . $signed['bytes'], $sig, $root['keys'][$id], OPENSSL_ALGO_SHA256) !== 1) {
                self::fail('Invalid authorized metadata signature.');
            }
            $valid++;
        }
        if ($valid < $root['roles'][$role]['threshold']) {
            self::fail('Required signing threshold not met.');
        }
    }

    public static function bootstrap(string $rootRaw, string $expectedFingerprint, string $domain, int $now): array
    {
        self::hashValue($expectedFingerprint, 'independently trusted root fingerprint');
        if (!hash_equals($expectedFingerprint, hash('sha256', $rootRaw))) {
            self::fail('Root does not match independent trust fingerprint.');
        }
        $root = self::root($rootRaw, $domain, $now);
        if ($root['metadata']['version'] !== 1) self::fail('Fresh installations require root version 1 and rotation chain.');
        self::requireRole($root, $root, 'root');
        return ['domain'=>$domain,'root_version'=>1,'root_sha256'=>$expectedFingerprint,'catalog_version'=>0,'catalog_sha256'=>null,'last_seen_utc'=>$now,'observed'=>[]];
    }

    private static function trustedRoot(string $rootRaw, array $state, int $now, bool $allowExpired = false): array
    {
        self::validateState($state, $now);
        if (!hash_equals($state['root_sha256'], hash('sha256', $rootRaw))) self::fail('Installed trusted root changed.');
        $root = self::root($rootRaw, $state['domain'], max($now, $state['last_seen_utc']), $allowExpired);
        if ($root['metadata']['version'] !== $state['root_version']) self::fail('Trusted root version mismatch.');
        // A rotated root can include signatures from the former root as well.
        self::requireRole($root, $root, 'root', false);
        return $root;
    }

    public static function validateState(array $state, int $now): void
    {
        self::object($state, ['domain','root_version','root_sha256','catalog_version','catalog_sha256','last_seen_utc','observed'], 'protected trust state');
        self::oneOf($state['domain'], self::DOMAINS, 'state domain');
        self::integer($state['root_version'], 1, 2147483647, 'state root version');
        self::hashValue($state['root_sha256'], 'state root digest');
        $catalog = self::integer($state['catalog_version'], 0, 2147483647, 'state catalog version');
        if ($catalog === 0) {
            if ($state['catalog_sha256'] !== null) self::fail('Invalid uninitialized catalog state.');
        } else self::hashValue($state['catalog_sha256'], 'state catalog digest');
        $last = self::integer($state['last_seen_utc'], 1, PHP_INT_MAX - self::CLOCK_SKEW, 'state clock');
        if ($now < $last - self::CLOCK_SKEW) self::fail('Clock moved backwards; correct Windows time before updating.');
        if (!is_array($state['observed'])) self::fail('Invalid observed package state.');
        foreach ($state['observed'] as $kind => $entry) {
            self::oneOf($kind, self::TYPES, 'observed package type');
            $entry = self::nested($entry, 'observed entry');
            self::object($entry, ['sequence','sha256'], 'observed entry');
            self::integer($entry['sequence'],1,2147483647,'observed sequence');
            self::hashValue($entry['sha256'],'observed digest');
        }
    }

    /** Sequential dual-threshold rollover. Expired old root only authorizes rotation. */
    public static function rotate(string $trusted, string $next, array $state, int $now): array
    {
        $old = self::trustedRoot($trusted, $state, $now, true);
        $new = self::root($next, $state['domain'], max($now, $state['last_seen_utc']));
        if ($new['metadata']['version'] !== $state['root_version'] + 1 || $new['metadata']['issued_at'] < $old['metadata']['issued_at']) self::fail('Nonsequential root rotation.');
        self::requireRole($new, $old, 'root', false);
        self::requireRole($new, $new, 'root', false);
        foreach (array_keys($new['signatures']) as $id) {
            if (!in_array($id, array_merge($old['roles']['root']['keyids'], $new['roles']['root']['keyids']), true)) self::fail('Unexpected root rotation signer.');
        }
        // High-water versions and observed package identities survive rotation.
        $state['root_version']++;
        $state['root_sha256'] = hash('sha256', $next);
        $state['last_seen_utc'] = max($now, $state['last_seen_utc']);
        return $state;
    }

    private static function releaseId(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 105 || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}\z/D', $value)) self::fail('Invalid release identifier.');
        return $value;
    }

    private static function catalog(string $rootRaw, string $raw, array $state, int $now): array
    {
        $root = self::trustedRoot($rootRaw, $state, $now);
        $signed = self::envelope($raw);
        self::requireRole($signed, $root, 'catalog');
        $m = $signed['metadata'];
        self::object($m, ['format','kind','product','domain','root_version','version','issued_at','expires_at','packages'], 'catalog');
        self::common($m, 'catalog', $state['domain'], max($now, $state['last_seen_utc']), 7 * 86400);
        if ($m['root_version'] !== $state['root_version']) self::fail('Catalog refers to an incompatible trust root.');
        $version = self::integer($m['version'],1,2147483647,'catalog version');
        if ($version < $state['catalog_version'] || ($version === $state['catalog_version'] && !hash_equals($state['catalog_sha256'], hash('sha256', $raw)))) {
            self::fail('Replayed or replaced catalog version.');
        }
        $seen = []; $releaseIds = [];
        foreach (self::listValue($m['packages'],0,200,'catalog packages') as $entry) {
            $entry = self::nested($entry,'catalog package');
            self::object($entry,['release_id','package_type','sequence','envelope_sha256','archive_sha256','archive_bytes','visibility'],'catalog package');
            $type = self::oneOf($entry['package_type'],self::TYPES,'package type');
            $seq = self::integer($entry['sequence'],1,2147483647,'package sequence');
            self::releaseId($entry['release_id']);
            self::hashValue($entry['envelope_sha256'],'package envelope digest');
            self::hashValue($entry['archive_sha256'],'archive digest');
            self::integer($entry['archive_bytes'],1,self::MAX_ARCHIVE,'archive size');
            self::oneOf($entry['visibility'],['private','public'],'visibility');
            $key = $type . ':' . $seq;
            if (isset($seen[$key]) || isset($releaseIds[$type . ':' . $entry['release_id']])) self::fail('Duplicate catalog package identity.');
            $seen[$key] = true; $releaseIds[$type . ':' . $entry['release_id']] = true;
        }
        return $m;
    }

    public static function acceptCatalog(string $root, string $catalog, array $state, int $now): array
    {
        $m = self::catalog($root,$catalog,$state,$now);
        $state['catalog_version'] = $m['version'];
        $state['catalog_sha256'] = hash('sha256',$catalog);
        $state['last_seen_utc'] = max($now,$state['last_seen_utc']);
        return ['catalog'=>$m,'state'=>$state];
    }

    private static function numericVersion(mixed $v): string
    {
        if (!is_string($v) || strlen($v) > 40 || !preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2,3}\z/D',$v)) self::fail('Invalid version in compatibility metadata.');
        return $v;
    }

    private static function versionRange(mixed $v, mixed $min, mixed $max, string $label): void
    {
        $value = self::numericVersion($v); $lo = self::numericVersion($min); $hi = self::numericVersion($max);
        if (version_compare($hi,$lo,'<') || version_compare($value,$lo,'<') || version_compare($value,$hi,'>')) self::fail('Incompatible ' . $label . '.');
    }

    private static function package(string $raw, array $root, string $domain, int $now): array
    {
        $signed = self::envelope($raw);
        self::requireRole($signed,$root,'package');
        $m = $signed['metadata'];
        self::object($m,['format','kind','product','domain','root_version','issued_at','expires_at','release_id','version','source_commit','package_type','sequence','visibility','approval_sha256','notes','archive_sha256','archive_bytes','file_manifest_sha256','compatibility'],'package');
        self::common($m,'package',$domain,$now,180*86400);
        if ($m['root_version'] !== $root['metadata']['version'] || !is_string($m['source_commit']) || !preg_match('/\A[a-f0-9]{40}\z/D',$m['source_commit']) || !is_string($m['version']) || $m['release_id'] !== $m['version'].'-'.$m['source_commit']) self::fail('Invalid package source or root binding.');
        self::releaseId($m['release_id']);
        $type = self::oneOf($m['package_type'],self::TYPES,'package type');
        self::integer($m['sequence'],1,2147483647,'package sequence');
        self::oneOf($m['visibility'],['private','public'],'visibility');
        self::hashValue($m['approval_sha256'],'approval record digest');
        self::hashValue($m['archive_sha256'],'archive digest');
        self::hashValue($m['file_manifest_sha256'],'file manifest digest');
        self::integer($m['archive_bytes'],1,self::MAX_ARCHIVE,'archive bytes');
        if (!is_string($m['notes']) || trim($m['notes']) === '' || strlen($m['notes']) > 65536) self::fail('Invalid release notes.');
        if ($domain === 'stable' && preg_match('/(?:^|-)(?:lab|beta)(?:-|\.|$)/',$m['version'])) self::fail('Lab or beta version prohibited in stable trust domain.');
        $c = self::nested($m['compatibility'],'compatibility');
        self::object($c,['platform','architecture','manager_min','manager_max','runtime_min','runtime_max','schema_from_min','schema_from_max','schema_to','migration','from_sequence_min','from_sequence_max'],'compatibility');
        self::oneOf($c['platform'],['windows'],'platform');
        self::oneOf($c['architecture'],['x64'],'architecture');
        self::numericVersion($c['manager_min']); self::numericVersion($c['manager_max']);
        self::versionRange($c['manager_min'],$c['manager_min'],$c['manager_max'],'manager range');
        $rmin=self::nested($c['runtime_min'],'runtime minimum');$rmax=self::nested($c['runtime_max'],'runtime maximum');
        self::object($rmin,self::RUNTIMES,'runtime min');self::object($rmax,self::RUNTIMES,'runtime max');
        foreach(self::RUNTIMES as $name) self::versionRange($rmin[$name],$rmin[$name],$rmax[$name],$name.' range');
        $min = self::integer($c['schema_from_min'],0,PHP_INT_MAX,'schema min');
        $max = self::integer($c['schema_from_max'],$min,PHP_INT_MAX,'schema max');
        $schema = self::integer($c['schema_to'],$max,PHP_INT_MAX,'target schema');
        $migration = self::oneOf($c['migration'],['none','schema','data'],'migration class');
        if ($migration === 'none' && ($schema !== $min || $schema !== $max)) self::fail('No-migration package changes schema.');
        if ($type !== 'application' && $type !== 'installer' && $migration !== 'none') self::fail('Manager/runtime metadata cannot request a data migration.');
        $from = self::integer($c['from_sequence_min'],0,2147483646,'minimum base');
        self::integer($c['from_sequence_max'],$from,$m['sequence']-1,'maximum base');
        return $m;
    }

    /**
     * Verify authorization + compatibility of a target, without modifying a
     * file, installed sequence, active release or DB. The caller must use the
     * protected installed-state context, not one supplied by the download.
     */
    public static function authorizePackage(string $rootRaw,string $catalogRaw,string $packageRaw,array $state,array $installed,string $expectedType,int $now): array
    {
        $root = self::trustedRoot($rootRaw,$state,$now);
        $catalog = self::catalog($rootRaw,$catalogRaw,$state,$now);
        if ($catalog['version'] !== $state['catalog_version'] || !hash_equals($state['catalog_sha256'] ?? '',hash('sha256',$catalogRaw))) self::fail('Catalog must first be accepted in protected state.');
        $m = self::package($packageRaw,$root,$state['domain'],max($now,$state['last_seen_utc']));
        self::oneOf($expectedType,self::TYPES,'expected package type');
        if ($m['package_type'] !== $expectedType) self::fail('Wrong package role for this operation.');
        $digest = hash('sha256',$packageRaw);
        $entry = null;
        foreach ($catalog['packages'] as $candidate) {
            if ($candidate['package_type'] === $expectedType && $candidate['sequence'] === $m['sequence']) {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null || $entry['release_id'] !== $m['release_id'] || $entry['visibility'] !== $m['visibility'] || !hash_equals($entry['envelope_sha256'],$digest) || !hash_equals($entry['archive_sha256'],$m['archive_sha256']) || $entry['archive_bytes'] !== $m['archive_bytes']) self::fail('Package not bound to the accepted catalog.');
        self::object($installed,['domain','platform','architecture','manager_version','runtime_versions','schema_version','sequences'],'installed compatibility context');
        $compat = $m['compatibility'];
        if ($installed['domain'] !== $state['domain'] || $installed['platform'] !== $compat['platform'] || $installed['architecture'] !== $compat['architecture']) self::fail('Incompatible client identity or platform.');
        self::versionRange($installed['manager_version'],$compat['manager_min'],$compat['manager_max'],'manager version');
        $runtime=self::nested($installed['runtime_versions'],'installed runtimes');
        self::object($runtime,self::RUNTIMES,'installed runtimes');
        foreach(self::RUNTIMES as $kind) self::versionRange($runtime[$kind],$compat['runtime_min'][$kind],$compat['runtime_max'][$kind],$kind);
        self::integer($installed['schema_version'],$compat['schema_from_min'],$compat['schema_from_max'],'installed schema');
        $sequences = self::nested($installed['sequences'],'installed sequences');
        self::object($sequences,self::TYPES,'installed sequences');
        foreach($sequences as $kind=>$seq) self::integer($seq,0,2147483647,'installed sequence '.$kind);
        $base = $sequences[$expectedType];
        if ($m['sequence'] <= $base || $base < $compat['from_sequence_min'] || $base > $compat['from_sequence_max']) self::fail('Package downgrade, replay or incompatible upgrade base.');
        // A fresh installer is never run on an existing installation.
        if ($expectedType === 'installer' && array_sum($sequences) !== 0) self::fail('Installer package cannot overwrite an existing installation.');
        $prior = $state['observed'][$expectedType] ?? null;
        if ($prior !== null && ($m['sequence'] < $prior['sequence'] || ($m['sequence'] === $prior['sequence'] && !hash_equals($prior['sha256'],$digest)))) self::fail('Previously observed package identity is newer or different.');
        $state['observed'][$expectedType] = ['sequence'=>$m['sequence'],'sha256'=>$digest];
        $state['last_seen_utc'] = max($now,$state['last_seen_utc']);
        return ['package'=>$m,'state'=>$state];
    }

    /** Bind the actual payload bytes. Detailed archive path checks are separate. */
    public static function verifyPayloadFiles(array $package,string $archive,string $fileManifest): void
    {
        clearstatcache(true,$archive);
        if (!is_file($archive) || is_link($archive) || filesize($archive) !== $package['archive_bytes']) self::fail('Unexpected archive size or path.');
        $hash = hash_file('sha256',$archive);
        if ($hash === false || !hash_equals($package['archive_sha256'],$hash)) self::fail('Archive content digest mismatch.');
        $raw = self::read($fileManifest,16*1024*1024);
        if (!hash_equals($package['file_manifest_sha256'],hash('sha256',$raw))) self::fail('File manifest digest mismatch.');
    }
}
