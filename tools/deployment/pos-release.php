<?php

declare(strict_types=1);

require __DIR__ . '/PosRelease.php';

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    $command = $argv[1] ?? '';
    $args = array_slice($argv, 2);
    $result = match ($command) {
        'build' => count($args) === 6 && ctype_digit($args[3]) ? PosRelease::build($args[0], $args[1], $args[2], (int) $args[3], $args[4], $args[5]) : throw new InvalidArgumentException('build SOURCE VERSION COMMIT SEQUENCE OUTPUT PRIVATE_KEY'),
        'verify' => count($args) === 4 ? PosRelease::verify(...$args) : throw new InvalidArgumentException('verify ARCHIVE MANIFEST SIGNATURE PUBLIC_KEY'),
        'stage' => count($args) === 4 ? PosRelease::stage(...$args) : throw new InvalidArgumentException('stage INSTALL_ROOT ARCHIVE MANIFEST SIGNATURE'),
        'verify-staged' => count($args) === 2 ? PosRelease::verifyStaged(...$args) : throw new InvalidArgumentException('verify-staged INSTALL_ROOT RELEASE_ID'),
        default => throw new InvalidArgumentException('Commands: build, verify, stage, verify-staged'),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'POS release: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
