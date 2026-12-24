<?php

namespace App\Libraries;

final class SafeCsvUpload
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ROWS = 20000;
    public const MAX_COLUMNS = 256;

    /** CSV is parsed as UTF-8 text only; never stored/served as uploaded bytes. */
    public static function validPath(mixed $path, int $maxBytes = self::MAX_BYTES): bool
    {
        if (!is_string($path) || !is_file($path) || is_link($path)
            || (ENVIRONMENT !== 'testing' && !is_uploaded_file($path))) {
            return false;
        }
        $size = @filesize($path);
        if ($size === false || $size < 1 || $size > $maxBytes) {
            return false;
        }
        $bytes = @file_get_contents($path);
        return $bytes !== false && mb_check_encoding($bytes, 'UTF-8')
            && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bytes);
    }

    public static function validFileArray(mixed $file): bool
    {
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !self::validPath($file['tmp_name'] ?? null) || !self::boundedRows($file['tmp_name'])) {
            return false;
        }
        // Some older CLI fixtures supply only the temp path. Real uploads
        // must have the CSV extension as well as valid bounded text/header data.
        return !isset($file['name']) && ENVIRONMENT === 'testing'
            || is_string($file['name'] ?? null) && strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) === 'csv';
    }
    private static function boundedRows(string $path): bool
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return false;
        }
        try {
            $rows = 0;
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if (++$rows > self::MAX_ROWS + 1 || count($row) > self::MAX_COLUMNS) {
                    return false;
                }
            }
            return $rows > 0;
        } finally {
            fclose($handle);
        }
    }
}
