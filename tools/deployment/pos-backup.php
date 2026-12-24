<?php

declare(strict_types=1);
require __DIR__ . '/PosDatabaseSnapshot.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    $args = array_slice($argv, 2);
    $result = match ($argv[1] ?? '') {
        'capture' => count($args) === 4 ? PosDatabaseSnapshot::capture(...$args) : throw new InvalidArgumentException('capture DUMP_EXE PROTECTED_CLIENT_OPTIONS DATABASE PRIVATE_BACKUP_ROOT'),
        'verify' => count($args) === 1 ? PosDatabaseSnapshot::verify(...$args) : throw new InvalidArgumentException('verify SNAPSHOT_DIRECTORY'),
        default => throw new InvalidArgumentException('Commands: capture, verify'),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR, 'POS snapshot: ' . $e->getMessage() . PHP_EOL); exit(1); }
