<?php

declare(strict_types=1);
require __DIR__ . '/PosWindowsConfig.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    $request = json_decode(stream_get_contents(STDIN, 32768), true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($request) || PHP_OS_FAMILY !== 'Windows') throw new RuntimeException('Native Windows configuration is required.');
    $root = realpath($request['root'] ?? '') ?: throw new RuntimeException('Installation root must exist.');
    $secrets = [];
    foreach (['bootstrap', 'root', 'runtime', 'migration', 'encryption', 'throttle'] as $key) $secrets[$key] = bin2hex(random_bytes(32));
    $pipe = 'POS_' . bin2hex(random_bytes(12)); $database = 'pos_initial_' . bin2hex(random_bytes(6));
    $files = PosWindowsConfig::render($root, $request['release_id'], $request['http_port'], $request['db_port'], $pipe, $database, $secrets);
    foreach ($files as $path => $text) {
        $file = $root . '/' . $path;
        if (!is_dir(dirname($file)) || file_exists($file) || is_link($file)) throw new RuntimeException('Fresh protected configuration directory required.');
        $stream = fopen($file, 'xb');
        if (!$stream) throw new RuntimeException('Cannot create new configuration.');
        try { if (fwrite($stream, $text) !== strlen($text) || !fflush($stream)) throw new RuntimeException('Cannot persist configuration.'); } finally { fclose($stream); }
    }
    echo json_encode(['database' => $database, 'pipe' => $pipe, 'created' => count($files)], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) { fwrite(STDERR, 'POS Windows configuration failed. No existing configuration was replaced.' . PHP_EOL); exit(1); }
