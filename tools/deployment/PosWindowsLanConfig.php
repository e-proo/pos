<?php

declare(strict_types=1);
require_once __DIR__.'/PosWindowsConfig.php';
require_once __DIR__.'/PosLanCertificate.php';

/** Render a private-network HTTPS candidate; no service or firewall mutation. */
final class PosWindowsLanConfig
{
    private static function fail(string $message): never { throw new RuntimeException($message); }

    public static function subnet(string $ip, int $prefix): string
    {
        if (!PosLanCertificate::privateIp($ip) || $prefix < 16 || $prefix > 30) self::fail('Choose a private IPv4 interface with a bounded /16 to /30 subnet.');
        $address = unpack('N',inet_pton($ip))[1];
        $mask = (0xFFFFFFFF << (32-$prefix)) & 0xFFFFFFFF;
        $network = $address & $mask;
        $broadcast = $network | (0xFFFFFFFF ^ $mask);
        if ($address === $network || $address === $broadcast || !PosLanCertificate::privateIp(long2ip($network)) || !PosLanCertificate::privateIp(long2ip($broadcast))) self::fail('Invalid private interface address or subnet boundary.');
        return long2ip($network).'/'.$prefix;
    }

    public static function apache(string $root, string $release, int $httpPort, int $tlsPort, string $ip, int $prefix, string $original): string
    {
        $root=str_replace('\\','/',$root);
        $cidr=self::subnet($ip,$prefix);
        if ($tlsPort < 1024 || $tlsPort > 65535 || $tlsPort === $httpPort) self::fail('HTTPS port must be distinct and between 1024 and 65535.');
        $local=str_replace("\r\n","\n",PosWindowsConfig::apacheLocal($root,$release,$httpPort));
        if (!hash_equals(hash('sha256',$local),hash('sha256',str_replace("\r\n","\n",$original)))) self::fail('Local Apache configuration is not the known installer template; manual review required.');
        $pattern="RewriteEngine On\nRewriteCond %{HTTP_HOST} !^(?:localhost|127\\.0\\.0\\.1):$httpPort$ [NC]\nRewriteRule ^ - [F,L]\n";
        if (substr_count($local,$pattern)!==1 || substr_count($local,'Require local')!==3) self::fail('Unexpected local configuration layout.');
        $local=str_replace($pattern,'',$local);
        $maintenance="RewriteCond \"$root/config/apache/update-block.flag\" -f\nRewriteRule ^ - [R=503,L]\nErrorDocument 503 \"POS is in maintenance. Ask the administrator.\"\n";
        if(substr_count($local,$maintenance)!==1)self::fail('Missing canonical maintenance gate.');
        $local=str_replace($maintenance,'',$local);
        $local=str_replace("Listen 127.0.0.1:$httpPort", "Listen 127.0.0.1:$httpPort\nListen 0.0.0.0:$tlsPort https",$local);
        $local=str_replace('LoadFile ',"LoadModule ssl_module modules/mod_ssl.so\nLoadModule alias_module modules/mod_alias.so\nLoadFile ",$local);
        $local=str_replace('Require local',"Require ip 127.0.0.1 $cidr",$local);
        $local=str_replace('# POS loopback-only initial setup. HTTPS/LAN is a separate explicitly verified configuration.','# POS HTTPS: network-independent IPv4 listener; only approved destination/host and private source are served.',$local);
        $escapedIp=str_replace('.','\\.',$ip);
        // Do not serve the application over HTTP. Keep the old local shortcut usable.
        return $local.<<<CONF

<VirtualHost 127.0.0.1:$httpPort>
    ServerName 127.0.0.1:$httpPort
    RewriteEngine On
    RewriteCond %{HTTP_HOST} !^(?:localhost|127\\.0\\.0\\.1):$httpPort$ [NC]
    RewriteRule ^ - [F,L]
    RewriteCond "$root/config/apache/update-block.flag" -f
    RewriteRule ^ - [R=503,L]
    Redirect 302 / https://127.0.0.1:$tlsPort/
</VirtualHost>
<VirtualHost 127.0.0.1:$tlsPort>
    ServerName 127.0.0.1:$tlsPort
    SSLEngine on
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCertificateFile "$root/config/tls/active/server.pem"
    SSLCertificateKeyFile "$root/config/tls/active/server-key.pem"
    RewriteEngine On
    RewriteCond %{REMOTE_ADDR} !^127\\.0\\.0\\.1$
    RewriteRule ^ - [F,L]
    RewriteCond %{HTTP_HOST} !^127\\.0\\.0\\.1:$tlsPort$ [NC]
    RewriteRule ^ - [F,L]
    RewriteCond "$root/config/apache/update-block.flag" -f
    RewriteRule ^ - [R=503,L]
    ErrorDocument 503 "POS is in maintenance. Ask the administrator."
</VirtualHost>
<VirtualHost *:$tlsPort>
    ServerName $ip:$tlsPort
    SSLEngine on
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCertificateFile "$root/config/tls/active/server.pem"
    SSLCertificateKeyFile "$root/config/tls/active/server-key.pem"
    RewriteEngine On
    # The wildcard socket avoids startup failure when DHCP or Wi-Fi is absent.
    # Never serve another interface/address, even with a forged allowed Host.
    RewriteCond %{SERVER_ADDR} !^$escapedIp$
    RewriteRule ^ - [F,L]
    RewriteCond %{HTTP_HOST} !^$escapedIp:$tlsPort$ [NC]
    RewriteRule ^ - [F,L]
    RewriteCond "$root/config/apache/update-block.flag" -f
    RewriteRule ^ - [R=503,L]
    RewriteCond "$root/config/apache/lan-enabled.flag" !-f
    RewriteRule ^ - [R=503,L]
    ErrorDocument 503 "POS local network is not enabled. Ask the administrator."
</VirtualHost>
CONF."\n";
    }

    /** Replace only specific configuration keys; preserve original database and secret values exactly. */
    public static function environment(string $original,string $ip,int $port): string
    {
        if (!PosLanCertificate::privateIp($ip) || $port < 1024 || $port > 65535) self::fail('Invalid approved HTTPS endpoint.');
        if (strlen($original)>1024*1024 || str_contains($original,"\0")) self::fail('Invalid application environment file.');
        $replace=[
            'app.baseURL'=>"'https://127.0.0.1:$port/'",
            'app.allowedHostnames'=>"'localhost,127.0.0.1,127.0.0.1:$port,$ip:$port'",
            'ALLOWED_HOSTNAMES'=>"'localhost,127.0.0.1,127.0.0.1:$port,$ip:$port'",
            'FORCE_HTTPS'=>'true', 'app.forceGlobalSecureRequests'=>'true', 'cookie.secure'=>'true','cookie.httponly'=>'true','cookie.samesite'=>"'Lax'",
        ];
        $keys=[];foreach($replace as $key=>$value)$keys[strtolower($key)]=[$key,$value];
        $seen=[];$actual=[];$result=[];
        $eol=str_contains($original,"\r\n")?"\r\n":"\n";
        foreach(preg_split('/\r\n|\n|\r/',$original) as $line){
            if(preg_match('/^\s*([A-Za-z][A-Za-z0-9_.]*)\s*=\s*(.*)$/D',$line,$m)){
                $key=strtolower($m[1]);
                if(isset($actual[$key]))self::fail('Duplicate environment setting; manual review required.');
                $actual[$key]=trim($m[2]," \t'\"");
                if(isset($keys[$key])){$result[]=$keys[$key][0].'='.$keys[$key][1];$seen[$key]=true;continue;}
            }
            $result[]=$line;
        }
        if(($actual['ci_environment']??null)!=='production'||($actual['database.default.hostname']??null)!=='127.0.0.1')self::fail('Expected production environment with a loopback-only database.');
        foreach($keys as $lower=>[$name,$value])if(!isset($seen[$lower]))$result[]=$name.'='.$value;
        return rtrim(implode($eol,$result),"\r\n").$eol;
    }
}
