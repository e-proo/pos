<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosFullBackup.php';
$root=sys_get_temp_dir().'/pos-full-backup-fixture-'.bin2hex(random_bytes(8));mkdir($root,0700);
register_shutdown_function(static function()use($root):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $e){if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($root);});
$count=0;function check(bool $ok,string $n):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$n);echo 'PASS '.++$count.': '.$n.PHP_EOL;}
function reject(callable $f,string $n):void{try{$f();}catch(Throwable){check(true,$n);return;}check(false,$n);}
function put(string $p,string $v):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);file_put_contents($p,$v);}
$install=$root.'/installed';$out=$root.'/backups';mkdir($out);$snap=$root.'/snapshot';$id='1.0.0-lab-'.str_repeat('a',40);$db='pos_initial_abc123abc123';
$dump="-- synthetic financial fixture\nINSERT INTO fake VALUES (45000);\n";put($snap.'/database.sql',$dump);put($snap.'/manifest.json',json_encode(['format'=>1,'database'=>$db,'database_sql_bytes'=>strlen($dump),'database_sql_sha256'=>hash('sha256',$dump)]));
put($install.'/control/installed.json',json_encode(['release'=>$id,'database'=>$db,'state'=>'ready_local_only']));
foreach(['config/app/.env','config/apache/httpd.conf','config/php/php.ini','config/db/my.ini','config/admin/root-client.ini','trust/release-public.pem','config/tls/active/server-key.pem','media/item_pics/item.png','writable/uploads/template.csv','management/pos-release.php'] as $p)put($install.'/'.$p,'SYNTHETIC-PRIVATE-'.$p);
foreach(['app/Config/App.php','public/index.php','vendor/autoload.php','spark','composer.json','composer.lock','LICENSE','.env.example','.release-manifest.json','.release-manifest.sig'] as $p)put($install.'/releases/'.$id.'/'.$p,'release-fixture-'.$p);
put($install.'/writable/session/ospos-session','must not restore');put($install.'/config/admin/backup.key','must not copy');put($install.'/config/tls/active/ca-key.pem','must not copy');put($install.'/logs/web.log','must not copy');
$key=$root.'/recovery.key';PosFullBackup::generateKey($key);PosFullBackup::generateKey($root.'/wrong.key');reject(fn()=>PosFullBackup::generateKey($key),'cannot overwrite recovery key');
$backup=PosFullBackup::capture($install,$snap,$out,$key);
check($backup['encrypted']&&$backup['integrity_verified']&&!$backup['restore_verified'],'encrypted complete backup verified without falsely claiming restore');
check(!str_contains(file_get_contents($backup['backup']),'SYNTHETIC-PRIVATE'),'plaintext secrets not present in encrypted artifact');
$staged=PosFullBackup::restoreStage($backup['backup'],$key,$root.'/recovery');check(!$staged['active_changed']&&$staged['database']===$db,'recovery staged separately');
foreach(['config/app/.env','config/admin/root-client.ini','config/tls/active/server-key.pem','media/item_pics/item.png','writable/uploads/template.csv','management/pos-release.php'] as $p)check(file_get_contents($root.'/recovery/'.$p)===file_get_contents($install.'/'.$p),'recovered exact '.$p);
check(file_get_contents($root.'/recovery/database/database.sql')===$dump,'financial database dump exact');
check(!file_exists($root.'/recovery/config/admin/backup.key')&&!file_exists($root.'/recovery/config/tls/active/ca-key.pem')&&!file_exists($root.'/recovery/writable/session/ospos-session'),'backup key, CA private key and old sessions excluded');
reject(fn()=>PosFullBackup::restoreStage($backup['backup'],$root.'/wrong.key',$root.'/wrong'),'wrong key rejected');
reject(fn()=>PosFullBackup::restoreStage($backup['backup'],$key,$root.'/recovery'),'existing recovery folder not overwritten');
copy($backup['backup'],$root.'/tampered.posbackup');file_put_contents($root.'/tampered.posbackup','x',FILE_APPEND);reject(fn()=>PosFullBackup::restoreStage($root.'/tampered.posbackup',$key,$root.'/tampered'),'trailing modified ciphertext rejected');
$data=file_get_contents($backup['backup']);put($root.'/truncated.posbackup',substr($data,0,-10));reject(fn()=>PosFullBackup::restoreStage($root.'/truncated.posbackup',$key,$root.'/truncated'),'truncated authenticated backup rejected');
$retention=PosFullBackup::verifyForRetention($backup['backup'],$key,$root);
check($retention['integrity_verified']&&!$retention['restore_verified']&&!$retention['active_changed']&&$retention['backup_sha256']===$backup['sha256']&&$retention['files']===$backup['files'],'retention streams exact encrypted archive without extracting or claiming restore');
check(glob($root.'/.retention-verify-*')===[],'retention verification leaves no plaintext scratch');
reject(fn()=>PosFullBackup::verifyForRetention($backup['backup'],$root.'/wrong.key',$root),'retention wrong key rejected');
reject(fn()=>PosFullBackup::verifyForRetention($root.'/tampered.posbackup',$key,$root),'retention tamper rejected');
reject(fn()=>PosFullBackup::verifyForRetention($root.'/truncated.posbackup',$key,$root),'retention truncated ciphertext rejected');
check(glob($root.'/.retention-verify-*')===[],'retention failures remove private scratch');
check(PosFullBackup::retentionSpaceRequired(1024)===2*1024*1024*1024+1024,'retention budget includes encrypted bytes and 2GiB live store reserve');
reject(fn()=>PosFullBackup::retentionSpaceRequired(0),'retention refuses empty backup budget');
reject(fn()=>PosFullBackup::retentionSpaceRequired(9*1024*1024*1024),'retention refuses excessive backup budget');
$free=disk_free_space($root);check(is_float($free)||is_int($free),'retention OS capacity measurement available');
$capacityCheck=new ReflectionMethod(PosFullBackup::class,'requireSpace');
reject(fn()=>$capacityCheck->invoke(null,$root,(int)$free+1024*1024*1024),'measured capacity denial without filling disk');
$cli=proc_open([getenv('POS_TEST_PHP')?:PHP_BINARY,dirname(__DIR__).'/deployment/pos-full-backup.php','verify-retention',$backup['backup'],$key,$root],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
if(!is_resource($cli))throw new RuntimeException('Cannot run real retention CLI.');
fclose($pipes[0]);$result=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($cli);
$cliProof=json_decode($result,true);
check($exit===0&&is_array($cliProof)&&$cliProof['backup_sha256']===$backup['sha256']&&$cliProof['integrity_verified']&&!$cliProof['restore_verified']&&$cliProof['active_changed']===false&&glob($root.'/.retention-verify-*')===[],'fixed retention CLI verifies actual encrypted artifact and cleans scratch');

put($install.'/control/lan-pending.json','{}');reject(fn()=>PosFullBackup::capture($install,$snap,$out,$key),'interrupted network maintenance blocks snapshot');
echo "Full backup acceptance: $count checks passed.\n";
