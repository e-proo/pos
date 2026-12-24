<?php

declare(strict_types=1);

/** Render fresh-install configurations without using shell interpolation or exposing secrets. */
final class PosWindowsConfig
{
    private static function fail(string $message): never { throw new InvalidArgumentException($message); }

    /** Canonical local-only Apache template. LAN activation must verify this original. */
    public static function apacheLocal(string $root, string $releaseId, int $httpPort): string
    {
        $root = str_replace('\\', '/', $root);
        if (!preg_match('~\A[A-Za-z]:/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z~D', $root) || strlen($root) > 90) self::fail('Invalid Windows installation root.');
        if (!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}\z/D', $releaseId) || strlen($releaseId) > 105 || $httpPort < 1024 || $httpPort > 65535) self::fail('Invalid local release or port.');
        $app = "$root/releases/$releaseId";
        $php = "$root/runtime/php";
        $apache = "$root/runtime/apache";
        $apacheConf = <<<CONF
# POS loopback-only initial setup. HTTPS/LAN is a separate explicitly verified configuration.
ServerRoot "$apache"
Listen 127.0.0.1:$httpPort
ServerName 127.0.0.1:$httpPort
ServerTokens Prod
ServerSignature Off
TraceEnable Off
Timeout 60
KeepAlive On
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule dir_module modules/mod_dir.so
# Required by the signed public/.htaccess (IndexIgnore), not permission to list.
LoadModule autoindex_module modules/mod_autoindex.so
LoadModule expires_module modules/mod_expires.so
LoadModule env_module modules/mod_env.so
LoadModule headers_module modules/mod_headers.so
LoadModule mime_module modules/mod_mime.so
LoadModule rewrite_module modules/mod_rewrite.so
LoadModule log_config_module modules/mod_log_config.so
LoadFile "$php/php8ts.dll"
LoadModule php_module "$php/php8apache2_4.dll"
PHPIniDir "$root/config/php"
TypesConfig "$apache/conf/mime.types"
ErrorLog "$root/logs/apache/error.log"
LogLevel warn
LogFormat "%h %t \\"%m %U %H\\" %>s %b" pos_private
CustomLog "$root/logs/apache/access.log" pos_private
PidFile "$root/logs/apache/httpd.pid"
DocumentRoot "$app/public"
SetEnv OSPOS_ENV_DIR "$root/config/app"
RewriteEngine On
RewriteCond %{HTTP_HOST} !^(?:localhost|127\\.0\\.0\\.1):$httpPort$ [NC]
RewriteRule ^ - [F,L]
RewriteCond "$root/config/apache/update-block.flag" -f
RewriteRule ^ - [R=503,L]
ErrorDocument 503 "POS is in maintenance. Ask the administrator."
<Directory />
    AllowOverride None
    Require all denied
</Directory>
<Directory "$app/public">
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require local
    DirectoryIndex index.php
    AcceptPathInfo On
    LimitRequestBody 20971520
    <Files "index.php">
        SetHandler application/x-httpd-php
    </Files>
    <FilesMatch "(?i)^(?!index\\.php$).*\\.(?:php[0-9]*|phar|phtml|cgi|pl|shtml)(?:\\.|$)">
        Require all denied
    </FilesMatch>
    <FilesMatch "(?i)^(?:\\..*|.*\\.(?:sql|env|ini|log|bak|backup|dump|sqlite3?|pem|key|pfx|p12|zip|tar|gz|7z|rar))$">
        Require all denied
    </FilesMatch>
</Directory>
<Directory "$root/media">
    AllowOverride None
    Options -Indexes -ExecCGI
    Require local
</Directory>
<Directory "$app/public/uploads">
    AllowOverride None
    Options -Indexes -ExecCGI
    Require local
    SetHandler none
</Directory>
<LocationMatch "^/uploads/(?![a-zA-Z0-9_][a-zA-Z0-9_.-]*\\.(?:png|jpe?g|gif|webp)$|item_pics/[a-zA-Z0-9_][a-zA-Z0-9_.-]*\\.(?:png|jpe?g|gif|webp)$)">
    Require all denied
</LocationMatch>
<LocationMatch "(?i)^/uploads/.*\\.(?:php[0-9]*|phtml|phar|cgi|pl|asp|aspx|shtml)(?:\\.|$)">
    Require all denied
</LocationMatch>
Header always set X-Content-Type-Options "nosniff"
Header always set X-Frame-Options "DENY"
CONF;
        return $apacheConf . "\n";
    }

    public static function render(string $root, string $releaseId, int $httpPort, int $dbPort, string $pipe, string $database, array $secrets): array
    {
        $root = str_replace('\\', '/', $root);
        if (!preg_match('~\A[A-Za-z]:/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z~D', $root) || strlen($root) > 90) self::fail('Use a short, dedicated, local Windows installation path without spaces.');
        if (!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}\z/D', $releaseId) || strlen($releaseId) > 105) self::fail('Invalid release ID.');
        if ($httpPort < 1024 || $httpPort > 65535 || $dbPort < 1024 || $dbPort > 65535 || $httpPort === $dbPort) self::fail('Use distinct local ports between 1024 and 65535.');
        if (!preg_match('/\APOS_[a-f0-9]{24}\z/D', $pipe) || !preg_match('/\Apos_initial_[a-f0-9]{12}\z/D', $database)) self::fail('Invalid isolated database or pipe identity.');
        foreach (['bootstrap', 'root', 'runtime', 'migration', 'encryption', 'throttle'] as $key) {
            if (!is_string($secrets[$key] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $secrets[$key])) self::fail('Fresh random secrets are required.');
        }
        if (count(array_unique($secrets)) !== count($secrets)) self::fail('Fresh credentials must be independent.');
        $app = "$root/releases/$releaseId";
        $php = "$root/runtime/php";
        $apache = "$root/runtime/apache";
        $db = "$root/runtime/mariadb";
        $apacheConf = self::apacheLocal($root, $releaseId, $httpPort);
        $phpIni = <<<INI
[PHP]
engine=On
expose_php=Off
display_errors=Off
display_startup_errors=Off
log_errors=On
error_reporting=E_ALL
error_log="$root/logs/apache/php-error.log"
date.timezone=Asia/Aden
memory_limit=256M
max_execution_time=120
max_input_time=60
post_max_size=16M
upload_max_filesize=10M
max_file_uploads=10
upload_tmp_dir="$root/writable/temp"
sys_temp_dir="$root/writable/temp"
allow_url_include=Off
session.use_strict_mode=1
session.use_only_cookies=1
session.cookie_httponly=1
session.cookie_samesite=Lax
extension_dir="$php/ext"
extension=php_mysqli.dll
extension=php_mbstring.dll
extension=php_intl.dll
extension=php_gd.dll
extension=php_zip.dll
extension=php_openssl.dll
extension=php_sodium.dll
extension=php_curl.dll
extension=php_fileinfo.dll
extension=php_pdo_mysql.dll
INI;
        $dbCommon = <<<INI
[mariadbd]
basedir="$db"
datadir="$root/data/mariadb"
port=$dbPort
bind-address=127.0.0.1
skip-name-resolve
local-infile=0
skip-log-bin
character-set-server=utf8mb4
collation-server=utf8mb4_unicode_ci
log-error="$root/logs/mariadb/error.log"
innodb-flush-log-at-trx-commit=1
secure-file-priv="$root/data/db-temp"
enable-named-pipe
socket=$pipe
INI;
        $dbBootstrap = $dbCommon . "\nskip-networking\n";
        $escapedDatabase = str_replace('_', '\\_', $database);
        $rootSecret = $secrets['root']; $migration = $secrets['migration']; $runtime = $secrets['runtime'];
        // No global grant, no wildcard database privileges, no remote root. Root remains local-pipe only.
        $bootstrapSql = <<<SQL
ALTER USER 'root'@'localhost' IDENTIFIED BY '$rootSecret';
DROP USER IF EXISTS 'root'@'127.0.0.1', 'root'@'::1', 'root'@'%', ''@'localhost', ''@'%';
CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'pos_migrate'@'127.0.0.1' IDENTIFIED BY '$migration';
CREATE USER 'pos_app'@'127.0.0.1' IDENTIFIED BY '$runtime';
GRANT ALL PRIVILEGES ON `$escapedDatabase`.* TO 'pos_migrate'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE TEMPORARY TABLES, LOCK TABLES, SHOW VIEW, EXECUTE ON `$escapedDatabase`.* TO 'pos_app'@'127.0.0.1';
SQL;
        $rootClient = "[client]\nprotocol=pipe\nsocket=$pipe\nuser=root\npassword=$rootSecret\n";
        $bootstrapClient = "[client]\nprotocol=pipe\nsocket=$pipe\nuser=root\npassword={$secrets['bootstrap']}\n";
        $environment = static function (string $user, string $password) use ($httpPort, $dbPort, $database, $secrets): string {
            return <<<ENV
CI_ENVIRONMENT=production
app.baseURL='http://127.0.0.1:$httpPort/'
app.allowedHostnames='localhost,127.0.0.1,localhost:$httpPort,127.0.0.1:$httpPort'
FORCE_HTTPS=false
POS_MODERN_UI=on
POS_EXTRA_EXPORT_FORMATS=off
database.default.hostname='127.0.0.1'
database.default.port=$dbPort
database.default.database='$database'
database.default.username='$user'
database.default.password='$password'
database.default.DBDriver='MySQLi'
database.default.DBPrefix='ospos_'
encryption.key='{$secrets['encryption']}'
throttle.key='{$secrets['throttle']}'
logger.threshold=4
app.db_log_enabled=false
ENV;
        };
        return [
            'config/apache/httpd.conf' => $apacheConf, 'config/php/php.ini' => $phpIni . "\n",
            'config/db/my.ini' => $dbCommon . "\n", 'config/admin/bootstrap.ini' => $dbBootstrap,
            'config/admin/bootstrap.sql' => $bootstrapSql . "\n", 'config/admin/bootstrap-client.ini' => $bootstrapClient,
            'config/admin/root-client.ini' => $rootClient, 'config/app/.env' => $environment('pos_migrate', $migration) . "\n",
            'config/admin/runtime.env' => $environment('pos_app', $runtime) . "\n",
        ];
    }
}
