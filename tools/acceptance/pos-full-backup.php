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
put($install.'/control/lan-pending.json','{}');reject(fn()=>PosFullBackup::capture($install,$snap,$out,$key),'interrupted network maintenance blocks snapshot');
echo "Full backup acceptance: $count checks passed.\n";
