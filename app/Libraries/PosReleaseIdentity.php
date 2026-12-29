<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Display-only release identity staged by the signed package build.
 * It does not affect the installation's update trust or config fingerprint.
 */
final class PosReleaseIdentity
{
    /**
     * @return array{version: string, commit: string}
     */
    public static function display(string $publicDirectory, string $defaultVersion, string $defaultCommit): array
    {
        $fallback = ['version' => $defaultVersion, 'commit' => $defaultCommit];
        $file     = rtrim($publicDirectory, '/\\') . DIRECTORY_SEPARATOR . 'epro-release.json';
        if (is_link($file) || !is_file($file)) {
            return $fallback;
        }

        // Bound the read even if a file is unexpectedly replaced or oversized.
        $json = @file_get_contents($file, false, null, 0, 1025);
        if (!is_string($json)) {
            return $fallback;
        }

        return self::decode($json) ?? $fallback;
    }

    /**
     * @return array{version: string, commit: string}|null
     */
    public static function decode(string $json): ?array
    {
        if (strlen($json) > 1024) {
            return null;
        }

        $data = json_decode($json, true, 4);
        if (!is_array($data) || count($data) !== 2 || !isset($data['version'], $data['commit'])
                             || !is_string($data['version']) || !is_string($data['commit'])
                             || strlen($data['version']) > 100
                             || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[A-Za-z0-9]+(?:[.-][A-Za-z0-9]+)*)?(?:\+[A-Za-z0-9]+(?:[.-][A-Za-z0-9]+)*)?\z/D', $data['version'])
                             || !preg_match('/\A[0-9a-fA-F]{40}\z/D', $data['commit'])) {
            return null;
        }

        return ['version' => $data['version'], 'commit' => strtolower($data['commit'])];
    }
}
