<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosWindowsLanConfig.php';
$count=0;
function check(bool $ok,string $name):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$count.': '.$name.PHP_EOL;}
function rejects(callable $fn,string $name):void{try{$fn();}catch(Throwable){check(true,$name);return;}check(false,$name);}
$root='C:/ProgramData/POS';$release='3.4.5-lab-'.str_repeat('a',40);$ip='192.168.1.123';$original=PosWindowsConfig::apacheLocal($root,$release,8091);
check(PosWindowsLanConfig::subnet($ip,24)==='192.168.1.0/24','canonical CIDR derived from interface prefix');
check(PosWindowsLanConfig::subnet('172.16.1.4',16)==='172.16.0.0/16','private /16 supported');
foreach([['8.8.8.8',24],['127.0.0.1',24],['192.168.1.0',24],['192.168.1.255',24],['10.1.1.1',8],['192.168.1.1',32],['192.168.1.999',24]] as [$bad,$prefix])rejects(fn()=>PosWindowsLanConfig::subnet($bad,$prefix),'unsafe or unbounded subnet rejected: '.$bad.'/'.$prefix);
$conf=PosWindowsLanConfig::apache($root,$release,8091,8443,$ip,24,$original);
check(str_contains(PosWindowsLanConfig::apache($root,$release,8091,8443,$ip,24,str_replace("\n","\r\n",str_replace("\r\n","\n",$original))),'lan-enabled.flag'),'Windows CRLF original template accepted without ignoring substantive changes');
check(str_contains($conf,'Listen 127.0.0.1:8091')&&str_contains($conf,'Listen 0.0.0.0:8443 https')&&!str_contains($conf,'Listen 192.168.1.123:8443')&&!str_contains($conf,'Listen 127.0.0.1:8443')&&preg_match_all('/^Listen /m',$conf)===2,'TLS startup is independent of the configured adapter address');
check(!str_contains($conf,'Listen 192.168.1.123:8091')&&str_contains($conf,'Redirect 302 / https://127.0.0.1:8443/'),'no LAN plaintext; old local shortcut redirects');
check(str_contains($conf,'<VirtualHost 127.0.0.1:8443>')&&str_contains($conf,'<VirtualHost *:8443>'),'distinct loopback and LAN request policies on one independent TLS socket');
check(substr_count($conf,'SSLProtocol -all +TLSv1.2 +TLSv1.3')===2,'only modern TLS in both virtual hosts');
check(substr_count($conf,'Require ip 127.0.0.1 192.168.1.0/24')===3&&str_contains($conf,'Require all denied'),'application and upload boundaries restrict private subnet');
check(str_contains($conf,'lan-enabled.flag')&&str_contains($conf,'RewriteRule ^ - [R=503,L]'),'LAN requests denied until trusted enable marker exists');
check(str_contains($conf,'RewriteCond %{SERVER_ADDR} !^192\.168\.1\.123$')&&str_contains($conf,'RewriteCond %{HTTP_HOST} !^192\.168\.1\.123:8443$ [NC]'),'LAN rejects unapproved destination and Host independently');
check(str_contains($conf,'RewriteCond %{REMOTE_ADDR} !^127\.0\.0\.1$')&&str_contains($conf,'RewriteCond %{HTTP_HOST} !^127\.0\.0\.1:8443$ [NC]'),'loopback virtual host rejects network source and forged Host');
rejects(fn()=>PosWindowsLanConfig::apache($root,$release,8091,8091,$ip,24,$original),'conflicting TLS port rejected');
rejects(fn()=>PosWindowsLanConfig::apache($root,$release,8091,8443,$ip,24,$original."\n# unknown change"),'modified original Apache config not overwritten');
$env="CI_ENVIRONMENT=production\napp.baseURL='http://127.0.0.1:8091/'\napp.allowedHostnames='localhost,127.0.0.1:8091'\nFORCE_HTTPS=false\ndatabase.default.hostname='127.0.0.1'\ndatabase.default.password='fixture-secret'\nencryption.key='fixture-encryption'\nthrottle.key='fixture-throttle'\n";
$new=PosWindowsLanConfig::environment($env,$ip,8443);
check(str_contains($new,"app.baseURL='https://127.0.0.1:8443/'")&&str_contains($new,'FORCE_HTTPS=true')&&str_contains($new,'app.forceGlobalSecureRequests=true'),'HTTPS application origin and enforcement enabled');
check(str_contains($new,'cookie.secure=true')&&str_contains($new,'cookie.httponly=true')&&str_contains($new,"cookie.samesite='Lax'"),'secure cookie flags enabled');
check(str_contains($new,"database.default.password='fixture-secret'")&&str_contains($new,"encryption.key='fixture-encryption'")&&str_contains($new,"throttle.key='fixture-throttle'"),'database credentials and encryption/throttle keys preserved');
check(str_contains($new,"ALLOWED_HOSTNAMES='localhost,127.0.0.1,127.0.0.1:8443,192.168.1.123:8443'"),'host alias precedence also restricted');
rejects(fn()=>PosWindowsLanConfig::environment($env."FORCE_HTTPS=false\n",$ip,8443),'duplicate environment key rejected');
rejects(fn()=>PosWindowsLanConfig::environment(str_replace('production','development',$env),$ip,8443),'development config rejected');
rejects(fn()=>PosWindowsLanConfig::environment(str_replace("database.default.hostname='127.0.0.1'","database.default.hostname='192.168.1.2'",$env),$ip,8443),'network-accessible database refused');
echo "Windows LAN config acceptance: $count checks passed.\n";
