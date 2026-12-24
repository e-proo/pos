<?php

declare(strict_types=1);
require dirname(__DIR__) . '/deployment/PosDatabaseSnapshot.php';
$root = sys_get_temp_dir() . '/pos-snapshot-test-' . bin2hex(random_bytes(10)); mkdir($root,0700);
register_shutdown_function(static function() use ($root): void { foreach (glob($root.'/*') ?: [] as $path) if (is_file($path)) unlink($path); rmdir($root); });
$count=0;
function check(bool $ok,string $name): void { global $count; if (!$ok) throw new RuntimeException('FAIL ' . $name); echo 'PASS ' . ++$count . ': ' . $name . PHP_EOL; }
function rejects(callable $fn,string $name): void { try { $fn(); } catch (Throwable) { check(true,$name); return; } check(false,$name); }
$dump="-- synthetic snapshot, not production data\nCREATE TABLE fixture (id INT);\nINSERT INTO fixture VALUES (1);\n";
file_put_contents($root.'/database.sql',$dump);
$manifest=['format'=>1,'snapshot_id'=>'fixture','database'=>'pos_fixture','database_sql_bytes'=>strlen($dump),'database_sql_sha256'=>hash('sha256',$dump)];
file_put_contents($root.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));
$result=PosDatabaseSnapshot::verify($root);
check($result['integrity_verified']&&!$result['restore_verified'],'hash verification does not pretend restore has been tested');
file_put_contents($root.'/database.sql','x',FILE_APPEND);
rejects(fn()=>PosDatabaseSnapshot::verify($root),'tampered dump rejected');
file_put_contents($root.'/database.sql',$dump);
$manifest['database_sql_sha256']=str_repeat('0',64);file_put_contents($root.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));
rejects(fn()=>PosDatabaseSnapshot::verify($root),'invalid manifest hash rejected');
unlink($root.'/manifest.json');
rejects(fn()=>PosDatabaseSnapshot::verify($root),'missing manifest rejected');
rejects(fn()=>PosDatabaseSnapshot::capture('not-a-client','not-a-file','bad;DROP',$root),'invalid database name rejected before process execution');
echo "Snapshot verification acceptance: $count checks passed.\n";
