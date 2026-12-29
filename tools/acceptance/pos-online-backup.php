<?php

declare(strict_types=1);

/** Real MariaDB concurrency/restore rehearsal. Run ONLY with a newly started
 * disposable localhost DB containing no non-system schemas. No store data. */
require dirname(__DIR__).'/deployment/PosFullBackup.php';
require dirname(__DIR__).'/deployment/PosUpdateTrustStore.php';
$port=getenv('POS_ONLINE_BACKUP_TEST_PORT');$dump=getenv('POS_ONLINE_BACKUP_TEST_DUMP');
if(getenv('POS_ONLINE_BACKUP_LAB')!=='yes'||!preg_match('/\A3[0-9]{4}\z/D',(string)$port)||!is_file((string)$dump))throw new RuntimeException('Dedicated disposable test server required.');
$db=new mysqli('127.0.0.1','root','','',(int)$port);
function expect(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAIL '.$name);echo "PASS $name\n";}
function putOnline(string $path,string $data):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$data);}
function removeOnline(string $path):void{if(!is_dir($path))return;foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $p){if($p->isDir())rmdir($p->getPathname());else unlink($p->getPathname());}rmdir($path);}
function keyOnline():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);}
function pubOnline(OpenSSLAsymmetricKey $k):string{return openssl_pkey_get_details($k)['key'];}
$schemas=$db->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME NOT IN ('mysql','information_schema','performance_schema','sys')")->num_rows;
expect($schemas===0,'empty disposable DB server');
$work=sys_get_temp_dir().'/pos-online-backup-test-'.bin2hex(random_bytes(8));mkdir($work,0700);
$suffix=bin2hex(random_bytes(6));$database='pos_candidate_'.$suffix;$username='pos_run_'.$suffix;$schema=str_replace('_','\\_',$database);$restored=$database.'_restore';
$password=bin2hex(random_bytes(32));$process=null;$writer=null;
try{
    $db->query("CREATE DATABASE `$database`");$db->query("CREATE USER '$username'@'127.0.0.1' IDENTIFIED BY '$password'");
    $db->query("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE TEMPORARY TABLES, LOCK TABLES, SHOW VIEW, EXECUTE ON `$schema`.* TO '$username'@'127.0.0.1'");
    $db->select_db($database);
    $db->query('CREATE TABLE shifts (id INT PRIMARY KEY, closed_at DATETIME NULL) ENGINE=InnoDB');
    $db->query('INSERT INTO shifts VALUES(1,NULL)');
    $db->query('CREATE TABLE sales (id INT PRIMARY KEY, shift_id INT, amount INT) ENGINE=InnoDB');
    $db->query('CREATE TABLE stock_ledger (id INT PRIMARY KEY, sale_id INT, qty INT) ENGINE=InnoDB');
    $db->query('INSERT INTO sales VALUES(1,1,100)');$db->query('INSERT INTO stock_ledger VALUES(1,1,-1)');
    $source=$work.'/source';$artifactDir=$work.'/artifact';$root=$work.'/installation';mkdir($artifactDir);mkdir($root);mkdir($root.'/releases');mkdir($root.'/control');
    foreach(['app/Config/Paths.php','public/index.php','public/.htaccess','writable/.htaccess','.env.example','vendor/autoload.php','spark','composer.json','composer.lock','LICENSE','public/resources/js/app.js','public/uploads/.htaccess','writable/uploads/importCustomers.csv'] as $path)putOnline($source.'/'.$path,'fixture:'.$path);
    putOnline($source.'/vendor/composer/installed.json','{"dev":false,"packages":[]}');
    putOnline($source.'/vendor/composer/installed.php','<?php return ["root"=>["dev"=>false]];');
    $repo=dirname(__DIR__,2);
    foreach(['app/Config/PosOnlineBackupContract.json','app/Libraries/OnlineBackupMediaLock.php','app/Libraries/SafeMedia.php','app/Controllers/Items.php','app/Controllers/Config.php'] as $path)putOnline($source.'/'.$path,file_get_contents($repo.'/'.$path));
    $now=time();$commit=str_repeat('a',40);$artifact=PosRelease::buildUnsigned($source,'1.0.0',$commit,2,$artifactDir,$now);
    [$rk,$ck,$pk]=[keyOnline(),keyOnline(),keyOnline()];$keys=[$rk,$ck,$pk];$ids=array_map(static fn($key)=>PosUpdateTrust::publicKeyId(pubOnline($key)),$keys);
    $rootMeta=['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-60,'expires_at'=>$now+3600,'keys'=>array_map(static fn($k)=>['id'=>PosUpdateTrust::publicKeyId(pubOnline($k)),'pem'=>pubOnline($k)],$keys),'roles'=>['root'=>['keyids'=>[$ids[0]],'threshold'=>1],'catalog'=>['keyids'=>[$ids[1]],'threshold'=>1],'package'=>['keyids'=>[$ids[2]],'threshold'=>1]]];
    $rootRaw=PosUpdateTrust::sign($rootMeta,$rk);$anchor=hash('sha256',$rootRaw);
    $runtime=['apache'=>'2.4.72','mariadb'=>'11.8.9','php'=>'8.4.29','vc'=>'14.52.37025.0'];
    $p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'beta','root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+1800,'release_id'=>$artifact['id'],'version'=>'1.0.0','source_commit'=>$commit,'sequence'=>2,'package_type'=>'application','visibility'=>'private','approval_sha256'=>str_repeat('b',64),'notes'=>'Disposable online backup fixture','archive_sha256'=>hash_file('sha256',$artifact['archive']),'archive_bytes'=>filesize($artifact['archive']),'file_manifest_sha256'=>hash_file('sha256',$artifact['manifest']),'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'2.0.0','runtime_min'=>$runtime,'runtime_max'=>$runtime,'schema_from_min'=>1,'schema_from_max'=>1,'schema_to'=>1,'migration'=>'none','from_sequence_min'=>1,'from_sequence_max'=>1]];
    $package=PosUpdateTrust::sign($p,$pk);$catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>1,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+1800,'packages'=>[['release_id'=>$p['release_id'],'package_type'=>'application','sequence'=>2,'visibility'=>'private','envelope_sha256'=>hash('sha256',$package),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']]]],$ck);
    $trust=$root.'/control/update-trust';PosUpdateTrustStore::initialize($trust,$rootRaw,$anchor,'beta',$now);PosUpdateTrustStore::acceptCatalog($trust,$anchor,$catalog,$now);
    $ctx=['domain'=>'beta','platform'=>'windows','architecture'=>'x64','manager_version'=>'1.0.0','runtime_versions'=>$runtime,'schema_version'=>1,'sequences'=>['application'=>1,'manager'=>1,'runtime'=>1,'installer'=>1]];
    PosUpdateTrustStore::verifyApplication($trust,$anchor,$catalog,$package,$ctx,$artifact['archive'],$artifact['manifest'],$now);
    PosRelease::stageBoundApplication($root.'/releases',$artifact['archive'],$artifact['manifest'],$p,$package);
    putOnline($root.'/control/update-trust.json',json_encode(['domain'=>'beta','anchor_sha256'=>$anchor],JSON_THROW_ON_ERROR));
    putOnline($root.'/control/installed.json',json_encode(['release'=>$p['release_id'],'sequence'=>2,'database'=>$database],JSON_THROW_ON_ERROR));
    putOnline($root.'/config/app/.env',"database.default.hostname='127.0.0.1'\ndatabase.default.port=$port\ndatabase.default.database='$database'\ndatabase.default.username='$username'\ndatabase.default.password='$password'\ndatabase.default.DBDriver='MySQLi'\n");
    $options=$root.'/config/admin/root-client.ini';putOnline($options,"[client]\nprotocol=tcp\nhost=127.0.0.1\nport=$port\nuser=root\n");
    foreach(['config/apache/httpd.conf','config/php/php.ini','config/db/my.ini','trust/release-public.pem','management/fixture','media/item.jpg','writable/uploads/template.csv'] as $path)putOnline($root.'/'.$path,'fixture:'.$path);
    $key=$root.'/config/admin/backup.key';PosFullBackup::generateKey($key);$output=$root.'/backups';mkdir($output);$private=$root.'/control/work';mkdir($private);
    expect(PosFullBackup::onlineContract($root),'signed current app and historical observation bind online contract');
    // Actual server grant-policy failures, with exact candidate credentials.
    // Every case must fail before creating an archive. The canonical grant is
    // restored afterward; never expand grants for a deployed device.
    $extra='SELECT, INSERT, UPDATE, DELETE, CREATE TEMPORARY TABLES, LOCK TABLES, SHOW VIEW, EXECUTE';
    $account="'$username'@'127.0.0.1'";
    $policyDenied=static function(string $label)use($root,$dump,$options,$private,$output,$key):void{
        $denied=false;try{PosFullBackup::captureOnline($root,$dump,$options,$private,$output,$key);}catch(RuntimeException $e){$denied=str_contains($e->getMessage(),'grant_policy');}
        expect($denied&&glob($output.'/*.posbackup')===[],$label);
    };
    // The actual MariaDB Windows ZIP initializes these built-in PUBLIC
    // grants even when the restricted POS account itself has no extra
    // grant. Reproduce both defaults on Linux CI as well; never regard
    // them as covering the active POS schema or satisfying its grants.
    $vendor='SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER, CREATE TEMPORARY TABLES, LOCK TABLES, CREATE VIEW, SHOW VIEW, CREATE ROUTINE, EVENT, TRIGGER, DELETE HISTORY, SHOW CREATE ROUTINE';
    $db->query("GRANT $vendor ON `test`.* TO PUBLIC");
    $db->query("GRANT $vendor ON `test\\_%`.* TO PUBLIC");
    $db->query("GRANT ALTER ROUTINE ON `test`.* TO PUBLIC");$policyDenied('unexpected PUBLIC privilege refused');$db->query("REVOKE ALTER ROUTINE ON `test`.* FROM PUBLIC");
    $db->query("GRANT SELECT ON `mysql`.* TO PUBLIC");$policyDenied('unexpected PUBLIC schema refused');$db->query("REVOKE SELECT ON `mysql`.* FROM PUBLIC");
    $db->query("GRANT SELECT ON `$schema`.* TO PUBLIC");$policyDenied('PUBLIC grant on active POS schema refused');$db->query("REVOKE SELECT ON `$schema`.* FROM PUBLIC");
    $db->query("GRANT SELECT ON `test`.* TO $account");$policyDenied('unexpected direct test-schema grant refused');$db->query("REVOKE SELECT ON `test`.* FROM $account");
    $db->query("GRANT CREATE ON `$schema`.* TO $account");$policyDenied('permanent DDL grant refused');$db->query("REVOKE CREATE ON `$schema`.* FROM $account");
    $db->query("GRANT SELECT ON `mysql`.* TO $account");$policyDenied('cross-schema grant refused');$db->query("REVOKE SELECT ON `mysql`.* FROM $account");
    $db->query("GRANT SELECT ON `$database`.* TO $account");$policyDenied('unescaped wildcard schema grant refused');$db->query("REVOKE SELECT ON `$database`.* FROM $account");
    $db->query("REVOKE UPDATE ON `$schema`.* FROM $account");$policyDenied('missing required runtime grant refused');$db->query("GRANT $extra ON `$schema`.* TO $account");
    $lease=new mysqli('127.0.0.1',$username,$password,$database,(int)$port);$lock='epro_pos_media_v1_'.md5($database);$lease->query("SELECT GET_LOCK('$lock',0)");
    $busy=PosFullBackup::captureOnline($root,$dump,$options,$private,$output,$key);
    expect($busy['state']==='deferred_busy'&&glob($output.'/*.posbackup')===[],'media writer lease defers backup without false success');
    $lease->close();
    $db->query('CREATE TABLE unsupported (id INT) ENGINE=MyISAM');
    $refused=false;try{PosFullBackup::captureOnline($root,$dump,$options,$private,$output,$key);}catch(RuntimeException){$refused=true;}
    expect($refused&&glob($output.'/*.posbackup')===[],'nontransactional table denied before snapshot');$db->query('DROP TABLE unsupported');
    // A separate worker commits pairs continually. It waits for actual backup
    // lease ownership before writing; this proves writes run while the lease
    // is held, rather than merely before and after the backup.
    $writerScript=$work.'/writer.php';
    putOnline($writerScript,<<<'WRITER'
<?php
[$script,$port,$database,$username,$password,$ready,$stop]=$argv;
$db=new mysqli('127.0.0.1',$username,$password,$database,(int)$port);
$lock='epro_pos_media_v1_'.md5($database);
for($tries=0;$tries<500;$tries++){if($db->query("SELECT IS_USED_LOCK('$lock') AS id")->fetch_assoc()['id']!==null)break;usleep(10000);}
if($tries===500)exit(2);
for($i=2;$i<1000&&!file_exists($stop);$i++){
    $db->begin_transaction();
    $db->query("INSERT INTO sales VALUES($i,1,100)");
    usleep(1000);
    $db->query("INSERT INTO stock_ledger VALUES($i,$i,-1)");
    $db->commit();
    if(!file_exists($ready))file_put_contents($ready,'yes');
}
WRITER);
    // Use the supplied PHP runner (not necessarily PHP_BINARY for extracted toolchains).
    $php=getenv('POS_ONLINE_BACKUP_TEST_PHP')?:PHP_BINARY;
    $ready=$work.'/writer.ready';$stop=$work.'/writer.stop';
    $process=proc_open([$php,$writerScript,$port,$database,$username,$password,$ready,$stop],[0=>['pipe','r'],1=>['file',$work.'/writer.out','wb'],2=>['file',$work.'/writer.err','wb']],$pipes);
    fclose($pipes[0]);
    $backup=PosFullBackup::captureOnline($root,$dump,$options,$private,$output,$key);
    file_put_contents($stop,'stop');$exit=proc_close($process);$process=null;
    expect($exit===0&&file_exists($ready),'real concurrent financial transaction committed while backup lease held');
    expect($backup['state']==='online_backup_verified'&&$backup['integrity_verified']&&$backup['sales_interrupted']===false,'encrypted full online backup verified');
    expect((int)$db->query('SELECT COUNT(*) AS n FROM shifts WHERE closed_at IS NULL')->fetch_assoc()['n']===1,'live shift stays open');
    $restoreStage=$work.'/restore';PosFullBackup::restoreStage($backup['backup'],$key,$restoreStage);
    $db->query("CREATE DATABASE `$restored`");
    $cli=getenv('POS_ONLINE_BACKUP_TEST_CLIENT');
    $import=proc_open([$cli,'--defaults-file='.$options,'--database='.$restored],[0=>['file',$restoreStage.'/database/database.sql','rb'],1=>['file',$work.'/restore.out','wb'],2=>['file',$work.'/restore.err','wb']],$importPipes);
    expect(proc_close($import)===0,'actual restored database import');
    $db->select_db($restored);$pairs=$db->query('SELECT (SELECT COUNT(*) FROM sales) AS sales,(SELECT COUNT(*) FROM stock_ledger) AS ledger,(SELECT COUNT(*) FROM sales s LEFT JOIN stock_ledger l ON l.sale_id=s.id WHERE l.id IS NULL) AS missing,(SELECT COUNT(*) FROM shifts WHERE closed_at IS NULL) AS open_shifts')->fetch_assoc();
    expect((int)$pairs['sales']>0&&(int)$pairs['sales']===(int)$pairs['ledger']&&(int)$pairs['missing']===0&&(int)$pairs['open_shifts']===1,'restored point-in-time financial pairs and open shift consistent');
    expect(hash_file('sha256',$root.'/media/item.jpg')===hash_file('sha256',$restoreStage.'/media/item.jpg'),'persistent media restored unchanged');
    expect($db->query("SELECT IS_FREE_LOCK('$lock') AS free")->fetch_assoc()['free']==1,'media lease released after backup');
}finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    // A dedicated disposable DB only; remove the synthetic/default
    // PUBLIC fixtures so rerunning this isolated test has no residue.
    try{$db->query("REVOKE ALL PRIVILEGES ON `test`.* FROM PUBLIC");}catch(mysqli_sql_exception){}
    try{$db->query("REVOKE ALL PRIVILEGES ON `test\\_%`.* FROM PUBLIC");}catch(mysqli_sql_exception){}
    try{$db->query("REVOKE SELECT ON `mysql`.* FROM PUBLIC");}catch(mysqli_sql_exception){}
    try{$db->query("REVOKE SELECT ON `$schema`.* FROM PUBLIC");}catch(mysqli_sql_exception){}
    $db->query("DROP DATABASE IF EXISTS `$restored`");$db->query("DROP DATABASE IF EXISTS `$database`");$db->query("DROP USER IF EXISTS '$username'@'127.0.0.1'");
    removeOnline($work);
}

