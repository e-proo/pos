<?php

declare(strict_types=1);
require dirname(__DIR__) . '/deployment/PosWindowsConfig.php';
$count=0;
function check(bool $ok,string $name): void { global $count;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$count.': '.$name.PHP_EOL; }
function rejects(callable $fn,string $name): void { try{$fn();}catch(Throwable){check(true,$name);return;}check(false,$name); }
$secrets=[];foreach(['bootstrap','root','runtime','migration','encryption','throttle'] as $k)$secrets[$k]=hash('sha256','fixture-only-'.$k);
$id='3.4.5-test-'.str_repeat('a',40);$pipe='POS_'.str_repeat('b',24);$db='pos_initial_'.str_repeat('c',12);
$render=fn($root='C:/ProgramData/POS',$http=8091,$sqlPort=3307,$dbName=null,$s=null)=>PosWindowsConfig::render($root,$id,$http,$sqlPort,$pipe,$dbName??$db,$s??$secrets);
$files=$render();$apache=$files['config/apache/httpd.conf'];$php=$files['config/php/php.ini'];$sql=$files['config/admin/bootstrap.sql'];$migrate=$files['config/app/.env'];$runtime=$files['config/admin/runtime.env'];
check(count($files)===9,'nine fresh configuration files, not live changes');
check(str_contains($apache,'LoadModule autoindex_module modules/mod_autoindex.so')&&str_contains($apache,'Options -Indexes +FollowSymLinks')&&!str_contains($apache,'Options +Indexes'),'signed htaccess IndexIgnore module loaded but browsing disabled');
check(str_contains($apache,'LoadModule expires_module modules/mod_expires.so'),'local static cache module loaded');
check(str_contains($apache,'Listen 127.0.0.1:8091')&&!str_contains($apache,'Listen 0.0.0.0'),'HTTP starts loopback only');
check(str_contains($files['config/db/my.ini'],'bind-address=127.0.0.1')&&str_contains($files['config/admin/bootstrap.ini'],'skip-networking'),'MariaDB loopback and bootstrap without TCP');
check(str_contains($apache,'DocumentRoot "C:/ProgramData/POS/releases/'.$id.'/public"')&&str_contains($apache,'<Directory />'),'only public document root');
check(str_contains($apache,'Require all denied')&&str_contains($apache,'SetHandler none')&&str_contains($apache,'<LocationMatch "(?i)^/uploads/'),'uploads executable rejection and static handler');
check(str_contains($php,'display_errors=Off')&&str_contains($php,'expose_php=Off'),'production PHP diagnostics hidden');
check(str_contains($sql,'ALTER USER \'root\'@\'localhost\'')&&str_contains($sql,"DROP USER IF EXISTS 'root'@'127.0.0.1'"),'root password rotated and TCP root removed');
check(str_contains($sql,"GRANT ALL PRIVILEGES ON `pos\\_initial\\_" )&&str_contains($sql,"TO 'pos_migrate'@'127.0.0.1'"),'migration privileges limited to exact escaped schema');
check(str_contains($sql,'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE TEMPORARY TABLES')&&!str_contains($sql,'GRANT ALL PRIVILEGES ON *.*'),'runtime privileges do not grant persistent DDL');
check(str_contains($migrate,"database.default.username='pos_migrate'")&&str_contains($runtime,"database.default.username='pos_app'")&&!str_contains($runtime,$secrets['migration'])&&!str_contains($runtime,$secrets['root']),'distinct migration, application and root credentials');
foreach(['encryption','throttle'] as $key)check(str_contains($migrate,$secrets[$key])&&str_contains($runtime,$secrets[$key]),'persistent '.$key.' key preserved when switching user');
check(!str_contains($apache,$secrets['root'])&&!str_contains($php,$secrets['runtime'])&&!str_contains($runtime,'pointofsale'),'no default credential or secret in web configuration');
foreach(['C:/','C:/POS/../Other','C:/POS"\nTest','//server/POS','C:/Program Files/POS'] as $unsafe)rejects(fn()=>$render($unsafe),'unsafe root rejected');
rejects(fn()=>$render('C:/POS',8091,8091),'port conflict rejected');
rejects(fn()=>$render('C:/POS',8091,3307,'pos_initial_foo`'),'unsafe database identity rejected');
$s=$secrets;$s['root']=$s['runtime'];rejects(fn()=>$render('C:/POS',8091,3307,$db,$s),'shared credentials rejected');
echo "Windows config acceptance: $count checks passed.\n";
