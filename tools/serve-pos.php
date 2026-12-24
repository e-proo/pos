<?php
/**
 * Guarded router for PHP's local development/LAN test server.
 * Start from repository root: php -S 127.0.0.1:8091 -t public tools/serve-pos.php
 * Use a proper public/ virtual host for actual store deployment.
 */
$public = realpath(__DIR__ . '/../public');
$root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
$deny = static function (int $status = 404): bool {
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $status === 503 ? 'Service unavailable.' : 'Not found.';
    return true;
};
if ($public === false || $root !== $public) {
    return $deny(503);
}
$raw = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($raw)) {
    return $deny();
}
$path = rawurldecode($raw);
if (str_contains($path, "\0") || str_contains($path, '\\')
    || preg_match('~(?:^|/)\\.(?:[^/]*)(?:/|$)~', $path)
    || preg_match('~%(?:2e|2f|5c|00)~i', $path)) {
    return $deny();
}
$relative = ltrim($path, '/');
if (preg_match('~^(?:app|vendor|writable|tests|tools|docs|docker|system|node_modules)(?:/|$)~i', $relative)
    || preg_match('~\\.(?:env|ini|sql|log|bak|backup|dump|sqlite3?|pem|key|pfx|p12|phar|phtml|phps)(?:$|/)~i', $relative)
    || preg_match('~^(?!index\\.php(?:/|$)).*\\.php[0-9]*(?:$|/)~i', $relative)) {
    return $deny();
}
if (str_starts_with(strtolower($relative), 'uploads/')) {
    if (!preg_match('~^uploads/(?:item_pics/)?[a-z0-9_][a-z0-9_.-]*\\.(?:png|jpe?g|gif|webp)$~i', $relative)
        || preg_match('~\\.(?:php[0-9]*|phtml|phar|cgi|pl|asp|aspx|shtml)(?:\\.|$)~i', $relative)) {
        return $deny();
    }
}
if ($relative !== '' && $relative !== 'index.php') {
    $file = realpath($public . DIRECTORY_SEPARATOR . $relative);
    if ($file !== false && is_file($file)) {
        if (!str_starts_with($file, $public . DIRECTORY_SEPARATOR)
            || !preg_match('~\\.(?:png|jpe?g|gif|webp|svg|ico|css|js|mjs|ttf|otf|woff2?|eot|json|txt|md|LICENSES)$~i', $file)) {
            return $deny();
        }
        return false; // PHP serves only the verified static file.
    }
}
$_SERVER['SCRIPT_FILENAME'] = $public . DIRECTORY_SEPARATOR . 'index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $public . DIRECTORY_SEPARATOR . 'index.php';
return true;
