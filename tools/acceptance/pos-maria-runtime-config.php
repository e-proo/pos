<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosMariaRuntimeConfiguration.php';
require dirname(__DIR__).'/deployment/PosWindowsConfig.php';
$n=0;function check(bool $v,string $label):void{global $n;if(!$v)throw new RuntimeException('FAIL '.$label);echo 'PASS '.++$n.': '.$label.PHP_EOL;}
function deny(callable $f,string $label):void{try{$f();}catch(Throwable){check(true,$label);return;}check(false,$label);}
$root='C:/POSFixture';$tx=str_repeat('a',32);$release='3.4.5-'.str_repeat('b',40);$pipe='POS_'.str_repeat('c',24);
$secret=[];foreach(['bootstrap','root','runtime','migration','encryption','throttle'] as $key)$secret[$key]=hash('sha256',$key);
$config=PosWindowsConfig::render($root,$release,18091,13307,$pipe,'pos_initial_abcdef123456',$secret);
$server=$config['config/db/my.ini'];$client=$config['config/admin/root-client.ini'];
$p=PosMariaRuntimeConfiguration::render($root,$tx,13308,$server,$client);
check(str_contains($p['server_ini'],'port=13308')&&str_contains($p['server_ini'],'bind-address=127.0.0.1')&&!str_contains($p['server_ini'],'port=13307'),'candidate endpoint is distinct loopback only');
check(str_contains($p['server_ini'],'datadir="'.$p['candidate_data'].'"')&&!str_contains($p['server_ini'],$root.'/data/mariadb'),'candidate datadir independent of original');
check(str_contains($p['server_ini'],'basedir="'.$p['candidate_binary'].'"')&&!str_contains($p['server_ini'],$root.'/runtime/mariadb'),'candidate binary root independent of original');
check(str_contains($p['server_ini'],'socket='.$p['pipe'])&&str_contains($p['client_ini'],'socket='.$p['pipe'])&&!str_contains($p['client_ini'],$pipe),'candidate root credentials use separate named pipe');
check(str_contains($p['client_ini'],'password='.$secret['root'])&&!str_contains($p['server_ini'],$secret['root']),'credential only in protected client configuration');
check(str_contains($p['server_ini'],'secure-file-priv="'.$p['scratch'].'/db-temp"')&&!str_contains($p['server_ini'],$root.'/logs/'),'candidate file and log paths independent');
deny(fn()=>PosMariaRuntimeConfiguration::render($root,$tx,13307,$server,$client),'same DB port refused');
deny(fn()=>PosMariaRuntimeConfiguration::render($root,'../escape',13308,$server,$client),'transaction traversal refused');
deny(fn()=>PosMariaRuntimeConfiguration::render($root,$tx,13308,$server."\n!include C:/other.ini\n",$client),'included configuration refused');
deny(fn()=>PosMariaRuntimeConfiguration::render($root,$tx,13308,str_replace('bind-address=127.0.0.1','bind-address=0.0.0.0',$server),$client),'non-loopback original configuration refused');
deny(fn()=>PosMariaRuntimeConfiguration::render($root,$tx,13308,$server."\nport=13309\n",$client),'duplicate port refused');
deny(fn()=>PosMariaRuntimeConfiguration::render($root,$tx,13308,$server,str_replace('user=root','user=pos_app',$client)),'non-admin candidate credentials refused');
deny(fn()=>PosMariaRuntimeConfiguration::render($root,$tx,13308,$server,str_replace($pipe,'OTHER_PIPE',$client)),'root client pipe mismatch refused');
echo "MariaDB runtime configuration: $n assertions passed.\n";
