<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosDatabaseLogicalFingerprint.php';

// Disposable integration fixture only, with explicitly supplied private test
// client/options. Never run against any live installed POS database.
if($argc!==3||getenv('POS_LOGICAL_DB_FIXTURE')!=='yes')throw new RuntimeException('Disposable logical database fixture only.');
[, $client,$options]=$argv;
function sql(string $s):void{
    global $client,$options;
    $p=proc_open([$client,'--defaults-file='.$options,'--batch','--execute='.$s],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
    if(!is_resource($p))throw new RuntimeException('Fixture client unavailable.');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($p)!==0)throw new RuntimeException('Fixture SQL rejected: '.$err);
}
function capture(string $db):array{global $client,$options;return PosDatabaseLogicalFingerprint::capture($client,$options,$db);}
$n=0;function accept(bool $v,string $label):void{global $n;if(!$v)throw new RuntimeException('FAIL '.$label);echo 'PASS '.++$n.': '.$label.PHP_EOL;}
function reject(callable $f,string $label):void{try{$f();}catch(Throwable){accept(true,$label);return;}accept(false,$label);}
$a='pos_fingerprint_'.bin2hex(random_bytes(5));$b='pos_fingerprint_'.bin2hex(random_bytes(5));$user='pos_run_'.bin2hex(random_bytes(6));
try{
    foreach([$a,$b] as $db){
        sql("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; USE `$db`; CREATE TABLE ospos_sales(id INT PRIMARY KEY,amount DECIMAL(12,3) NOT NULL,note VARBINARY(128) NULL) ENGINE=InnoDB; CREATE TABLE ospos_child(id INT PRIMARY KEY,sale_id INT NOT NULL,CONSTRAINT fk_sale FOREIGN KEY(sale_id) REFERENCES ospos_sales(id)) ENGINE=InnoDB; CREATE TABLE ospos_duplicates(value VARBINARY(128) NULL) ENGINE=InnoDB; CREATE TABLE ospos_sessions(id VARBINARY(128) PRIMARY KEY,data BLOB) ENGINE=InnoDB; CREATE TABLE ospos_audit(id INT NOT NULL) ENGINE=InnoDB; CREATE TRIGGER ospos_sale_insert AFTER INSERT ON ospos_sales FOR EACH ROW INSERT INTO ospos_audit VALUES(NEW.id);");
    }
    sql("USE `$a`; INSERT INTO ospos_sales VALUES(1,25.125,X'D8B3D8A7D984D985'),(2,-5.000,NULL),(3,0.000,''); INSERT INTO ospos_child VALUES(1,1); INSERT INTO ospos_duplicates VALUES(X'001F0A'),(NULL),(''),(X'001F0A'); INSERT INTO ospos_sessions VALUES('first',X'01');");
    sql("USE `$b`; INSERT INTO ospos_sales VALUES(3,0.000,''),(2,-5.000,NULL),(1,25.125,X'D8B3D8A7D984D985'); INSERT INTO ospos_child VALUES(1,1); INSERT INTO ospos_duplicates VALUES(''),(X'001F0A'),(X'001F0A'),(NULL); INSERT INTO ospos_sessions VALUES('different',X'ff');");
    $first=capture($a);$second=capture($b);
    accept($first['sha256']===$second['sha256']&&$first['tables']===4&&$first['triggers']===1&&$first['rows']===11,'same logical rows in different physical order, exact foreign keys/triggers and transient sessions omitted');
    sql("USE `$b`; UPDATE ospos_sales SET amount=-5.001 WHERE id=2;");$changed=capture($b);
    accept($changed['sha256']!==$first['sha256']&&$changed['schema_sha256']===$first['schema_sha256'],'one fractional change detected without schema change');
    sql("USE `$b`; UPDATE ospos_sales SET amount=-5.000,note='' WHERE id=2;");
    accept(capture($b)['sha256']!==$first['sha256'],'NULL differs from empty byte string');
    sql("USE `$b`; UPDATE ospos_sales SET note=NULL WHERE id=2; DELETE FROM ospos_duplicates WHERE value=X'001F0A' LIMIT 1;");
    accept(capture($b)['sha256']!==$first['sha256'],'duplicate multiplicity is protected');
    sql("USE `$b`; INSERT INTO ospos_duplicates VALUES(X'001F0A'); CREATE INDEX amount_index ON ospos_sales(amount);");
    accept(capture($b)['schema_sha256']!==$first['schema_sha256'],'different index definition detected');
    sql("USE `$b`; DROP INDEX amount_index ON ospos_sales; DROP TRIGGER ospos_sale_insert; CREATE TRIGGER ospos_sale_insert AFTER INSERT ON ospos_sales FOR EACH ROW INSERT INTO ospos_audit VALUES(NEW.id+1);");
    accept(capture($b)['schema_sha256']!==$first['schema_sha256'],'different trigger action detected');
    sql("USE `$b`; CREATE VIEW ospos_view AS SELECT id FROM ospos_sales;");
    reject(fn()=>capture($b),'unreviewed view fails closed');
    reject(fn()=>capture('mysql'),'non-POS schema rejected');
    $privBefore=PosDatabaseLogicalFingerprint::privileges($client,$options,$a);
    sql("CREATE USER '$user'@'localhost' IDENTIFIED BY 'fixture-only-Password'; GRANT SELECT ON `$a`.* TO '$user'@'localhost';");
    $privAdded=PosDatabaseLogicalFingerprint::privileges($client,$options,$a);
    accept($privAdded['accounts']===$privBefore['accounts']+1&&$privAdded['sha256']!==$privBefore['sha256'],'added runtime account and grant change privilege fingerprint');
    sql("ALTER USER '$user'@'localhost' ACCOUNT LOCK;");
    accept(PosDatabaseLogicalFingerprint::privileges($client,$options,$a)['sha256']!==$privAdded['sha256'],'account lock state protected');
    sql("ALTER USER '$user'@'localhost' ACCOUNT UNLOCK; GRANT INSERT ON `$a`.* TO '$user'@'localhost';");
    accept(PosDatabaseLogicalFingerprint::privileges($client,$options,$a)['sha256']!==$privAdded['sha256'],'additional schema permission detected');
    accept(!str_contains(json_encode($privAdded),'fixture-only-Password'),'privilege proof does not expose credential values');
    accept(!str_contains(json_encode($first),'D8B3D8A7D984D985')&&!str_contains(json_encode($first),'25.125'),'fingerprint result exposes no row values');
}finally{sql("DROP DATABASE IF EXISTS `$a`; DROP DATABASE IF EXISTS `$b`; DROP USER IF EXISTS '$user'@'localhost';");}
echo "Logical database reconciliation: $n assertions passed.\n";
