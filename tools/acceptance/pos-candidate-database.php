<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosCandidateDatabase.php';
$root=sys_get_temp_dir().'/pos-candidate-fixture-'.bin2hex(random_bytes(8));mkdir($root,0700);register_shutdown_function(static function()use($root):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $e){if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($root);});
$count=0;function check(bool $ok,string $n):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$n);echo 'PASS '.++$count.': '.$n.PHP_EOL;}
function reject(callable $f,string $n):void{try{$f();}catch(Throwable){check(true,$n);return;}check(false,$n);}
$env="CI_ENVIRONMENT=production\ndatabase.default.hostname='127.0.0.1'\ndatabase.default.database='pos_initial_fixture'\ndatabase.default.username='pos_app'\ndatabase.default.password='fixture-secret'\nencryption.key='unchanged-key'\n";file_put_contents($root.'/original.env',$env);mkdir($root.'/work');
$meta=PosCandidateDatabase::prepare($root.'/original.env',$root.'/work','pos_candidate_abcdef123456',3307,18123);
check($meta['database']!==$meta['previous_database']&&$meta['migration_user']!==$meta['runtime_user'],'separate candidate DB and users');
$sql=file_get_contents($root.'/work/create.sql');$lock=file_get_contents($root.'/work/lock.sql');$run=file_get_contents($root.'/work/runtime.env');
check(!str_contains($sql,'ON *.*')&&str_contains($sql,'pos\\_candidate\\_abcdef123456'),'grants limited to exact escaped candidate schema');
check(str_contains($lock,'ACCOUNT LOCK')&&str_contains($lock,'TRIGGER')&&!str_contains($lock,'DROP USER'),'trigger definer locked and narrowed rather than dropped');
check(str_contains($run,"encryption.key='unchanged-key'")&&!str_contains($run,'fixture-secret'),'encryption preserved and DB credentials replaced');
check(str_contains(file_get_contents($root.'/work/probe.env'),"app.baseURL='http://127.0.0.1:18123/'"),'probe isolated to loopback port');
reject(fn()=>PosCandidateDatabase::prepare($root.'/original.env',$root.'/work','pos_initial_fixture',3307,18123),'same original database is refused');
function dump(string $folder,string $sql):void{mkdir($folder);file_put_contents($folder.'/database.sql',$sql);file_put_contents($folder.'/manifest.json',json_encode(['format'=>1,'database'=>'pos_initial_fixture','database_sql_bytes'=>strlen($sql),'database_sql_sha256'=>hash('sha256',$sql)]));}
$line='/*!50003 CREATE*/ /*!50017 DEFINER=`pos_migrate`@`127.0.0.1`*/ /*!50003 TRIGGER `ospos_test` AFTER INSERT ON `ospos_items` FOR EACH ROW BEGIN';$data="INSERT INTO `ospos_items` VALUES ('example DEFINER = text');\n";
dump($root.'/good',$data.$line."\nEND */;;\n");$result=PosCandidateDatabase::rewriteDump($root.'/good',$root.'/candidate.sql',1);$restored=file_get_contents($root.'/candidate.sql');
check($result['rebound_triggers']===1&&!str_contains($restored,'DEFINER=`pos_migrate`')&&str_contains($restored,$data),'only vendor trigger definer rewritten, user data left intact');
dump($root.'/bad',"USE `pos_initial_fixture`;\n");reject(fn()=>PosCandidateDatabase::rewriteDump($root.'/bad',$root.'/bad.sql',0),'cross-database USE refused');
reject(fn()=>PosCandidateDatabase::rewriteDump($root.'/good',$root.'/bad-count.sql',2),'trigger inventory mismatch refused');
check(!file_exists($root.'/bad.sql')&&!file_exists($root.'/bad-count.sql'),'failed candidate dump never retained');
$win='C:/POSLab';$release='3.4.5-'.str_repeat('a',40);$transaction=str_repeat('b',32);
$probe=PosCandidateDatabase::runtimeProbeConfig($win,$release,18234,$transaction,['php']);
check(str_contains($probe['apache'],'Listen 127.0.0.1:18234')&&str_contains($probe['apache'],'ServerRoot "C:/POSLab/runtime/apache"'),'isolated runtime probe preserves unchanged Apache and loopback only');
check(str_contains($probe['apache'],$probe['scratch'].'/app/public')&&!str_contains($probe['apache'],'/releases/'),'probe document root is isolated app copy');
check(!str_contains($probe['apache'],'C:/POSLab/config/')&&!str_contains($probe['apache'],'C:/POSLab/logs/')&&!str_contains($probe['apache'],'C:/POSLab/media'),'probe never references live config, log or media paths');
check(str_contains($probe['apache'],$probe['php_root'].'/php8apache2_4.dll')&&str_contains($probe['php_ini'],$probe['php_root'].'/ext'),'selected PHP module and extensions point to same candidate');
check(str_contains($probe['php_ini'],$probe['scratch'].'/app/writable/temp')&&!str_contains($probe['php_ini'],'C:/POSLab/writable/'),'PHP temporary and error paths isolated');
$pair=PosCandidateDatabase::runtimeProbeConfig($win,$release,18235,$transaction,['php','apache']);
check(str_contains($pair['apache'],'ServerRoot "'.$pair['apache_root'].'"')&&str_contains($pair['apache_root'],'/native-candidates/apache'),'paired web runtime uses both candidate trees');
reject(fn()=>PosCandidateDatabase::runtimeProbeConfig($win,$release,18234,'../escape',['php']),'runtime probe transaction traversal denied');
reject(fn()=>PosCandidateDatabase::runtimeProbeConfig($win,$release,18234,$transaction,['mariadb']),'database engine not a web probe component');
reject(fn()=>PosCandidateDatabase::runtimeProbeConfig($win,$release,18234,$transaction,['php','php']),'duplicate component selection denied');
reject(fn()=>PosCandidateDatabase::runtimeProbeConfig($win,$release,80,$transaction,['php']),'privileged probe port denied');
$engine=PosCandidateDatabase::runtimeProbeConfig($win,$release,18236,$transaction,[]);
check($engine['php_root']===$win.'/runtime/php'&&$engine['apache_root']===$win.'/runtime/apache'&&!str_contains($engine['apache'],$win.'/releases/'),'engine probe uses unchanged web binaries and private copy');
$input=$env."database.default.port=13307\n";
$engineEnv=PosCandidateDatabase::renderEngineProbeEnvironment($input,'pos_initial_fixture',13308,18236);
check(str_contains($engineEnv,"database.default.port=13308")&&!str_contains($engineEnv,'port=13307')&&str_contains($engineEnv,"database.default.username='pos_app'")&&str_contains($engineEnv,"app.baseURL='http://127.0.0.1:18236/'"),'same isolated engine schema on distinct loopback port with restricted user');
reject(fn()=>PosCandidateDatabase::renderEngineProbeEnvironment($input,'pos_initial_fixture',13307,18236),'engine application cannot use original DB port');
reject(fn()=>PosCandidateDatabase::renderEngineProbeEnvironment(str_replace("username='pos_app'","username='root'",$input),'pos_initial_fixture',13308,18236),'engine probe cannot use root credentials');
reject(fn()=>PosCandidateDatabase::renderEngineProbeEnvironment($input,'pos_other',13308,18236),'engine probe cannot switch schema identity');
echo "Candidate database acceptance: $count checks passed.\n";
