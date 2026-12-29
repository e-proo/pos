<?php

declare(strict_types=1);
require_once __DIR__.'/PosDatabaseSnapshot.php';

/** Authenticated, encrypted portable backup. Restore only into a new staging directory. */
final class PosFullBackup
{
    private const MAGIC="POSBACKUP1\n";
    private const CHUNK=1048576;
    private const MAX_BYTES=8*1024*1024*1024;
    private const MAX_FILES=50000;
    private const RETENTION_RESERVE=2*1024*1024*1024;
    private static function fail(string $m):never{throw new RuntimeException($m);}
    private static function writeAll($f,string $data):void{while($data!==''){$n=fwrite($f,$data);if($n===false||$n===0)self::fail('Backup write failed.');$data=substr($data,$n);}}
    private static function readExactly($f,int $length):string{$data='';while(strlen($data)<$length&&!feof($f)){$x=fread($f,$length-strlen($data));if($x===false||($x===''&&!feof($f)))self::fail('Backup read failed.');$data.=$x;}if(strlen($data)!==$length)self::fail('Encrypted backup is truncated.');return $data;}
    private static function sha(string $p):string{return hash_file('sha256',$p)?:self::fail('Cannot hash backup material.');}
    private static function key(string $p):string{if(is_link($p)||!is_file($p)||filesize($p)!==SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES)self::fail('Recovery key file missing or invalid.');$k=file_get_contents($p);return is_string($k)?$k:self::fail('Cannot read recovery key.');}
    public static function generateKey(string $path):array{
        if(file_exists($path)||is_link($path)||!is_dir(dirname($path)))self::fail('New protected recovery key path required.');
        $f=@fopen($path,'xb');if(!$f)self::fail('Cannot create recovery key.');
        try{if(PHP_OS_FAMILY!=='Windows'&&!chmod($path,0600))self::fail('Cannot protect recovery key.');self::writeAll($f,sodium_crypto_secretstream_xchacha20poly1305_keygen());if(!fflush($f))self::fail('Cannot persist recovery key.');}finally{fclose($f);}
        return ['key_created'=>true,'key_fingerprint_sha256'=>self::sha($path),'keep_separate_offline_copy'=>true];
    }
    private static function path(string $p):void{
        if($p===''||strlen($p)>300||!preg_match('//u',$p)||preg_match('/[<>:"\\\\|?*\x00-\x1f\x7f]/',$p))self::fail('Unsafe backup path.');
        foreach(explode('/',$p) as $part)if($part===''||$part==='.'||$part==='..'||preg_match('/[. ]$/',$part)||preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i',$part))self::fail('Unsafe backup path component.');
    }
    private static function allowed(string $p):bool{
        if(in_array($p,['database/database.sql','database/manifest.json','control/installed.json','control/lan-state.json','control/update-trust.json','trust/release-public.pem'],true))return true;
        if(str_starts_with($p,'config/')){
            $allowed=['config/app/.env','config/apache/httpd.conf','config/apache/lan-enabled.flag','config/php/php.ini','config/db/my.ini','config/admin/root-client.ini','config/tls/active/ca.pem','config/tls/active/ca.crt','config/tls/active/server.pem','config/tls/active/server-key.pem','config/tls/active/server.csr'];
            return in_array($p,$allowed,true);
        }
        if(str_starts_with($p,'release/')){
            $rel=substr($p,8);if(in_array($rel,['spark','composer.json','composer.lock','LICENSE','.env.example','.release-manifest.json','.release-manifest.sig','.pos-file-manifest.json','.pos-package-envelope.json'],true))return true;
            return (bool)preg_match('~^(?:app|vendor|public)/~D',$rel)&&!preg_match('~(?:^|/)(?:\.env(?:\.|$)|\.git(?:/|$))~i',$rel)&&!str_starts_with($rel,'public/uploads/');
        }
        return preg_match('~^(?:media|writable/uploads|management|bootstrap|manager)/~D',$p)===1&&!preg_match('~(?:^|/)(?:\.env(?:\.|$)|\.git(?:/|$)|ca-key\.pem|backup\.key)(?:/|$)~i',$p);
    }
    private static function file(string $root,string $path):string{
        $full=$root.'/'.str_replace('\\','/',$path);$real=realpath($full);
        if($real===false||is_link($full)||!is_file($real)||!str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$root).'/'))self::fail('Unexpected backup file boundary.');return $real;
    }
    private static function directoryFiles(string $root,string $source,string $prefix,array &$files):void{
        $dir=$root.'/'.$source;if(!is_dir($dir)||is_link($dir))self::fail('Expected backup directory unavailable.');$base=realpath($dir);if($base===false)self::fail('Backup directory unavailable.');
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
        foreach($it as $e){$rel=str_replace(DIRECTORY_SEPARATOR,'/',substr($e->getPathname(),strlen($base)+1));$path=$prefix.'/'.$rel;
            // The active release uploads junction is intentionally excluded; media is captured separately.
            if(str_starts_with($path,'release/public/uploads/')||$path==='release/public/uploads')continue;
            if($e->isLink())self::fail('Unexpected link in persistent backup directory.');if(!$e->isFile())continue;
            if(!self::allowed($path))continue;self::path($path);$files[$path]=self::file($base,$rel);
        }
    }
    private static function installed(string $root):array{
        $state=json_decode(file_get_contents(self::file($root,'control/installed.json')),true,16,JSON_THROW_ON_ERROR);
        if(!is_array($state)||!is_string($state['release']??null)||!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}\z/D',$state['release'])||!is_string($state['database']??null)||!preg_match('/\Apos_[a-z0-9_]{1,55}\z/D',$state['database']))self::fail('Invalid installed generation.');
        if(file_exists($root.'/control/lan-pending.json'))self::fail('Unfinished LAN maintenance; do not back up a partially switched configuration.');return $state;
    }
    /** Recognize only an actually observed signed application with the exact online-media contract. */
    public static function onlineContract(string $installation): bool
    {
        $root=realpath($installation)?:self::fail('Installation unavailable.');
        $state=self::installed($root);$base=$root.'/releases/'.$state['release'];
        $contract='app/Config/PosOnlineBackupContract.json';
        // Old installed applications retain the previous, closed-shift backup path.
        if(!is_file($base.'/'.$contract)||!is_file($base.'/.pos-package-envelope.json'))return false;
        require_once __DIR__.'/PosUpdateTrustStore.php';
        $marker=self::file($base,$contract);
        if(file_get_contents($marker)!=="{\"format\":1,\"protocol\":\"mariadb-advisory-lock-v1\",\"lock_prefix\":\"epro_pos_media_v1_\"}\n")self::fail('Unknown online backup application contract.');
        $d=json_decode(PosUpdateTrust::read(self::file($root,'control/update-trust.json'),65536),true,16,JSON_THROW_ON_ERROR);
        $packageRaw=PosUpdateTrust::read(self::file($base,'.pos-package-envelope.json'));$package=PosUpdateTrust::payload($packageRaw);
        if(($package['release_id']??null)!==$state['release']||($package['sequence']??null)!==$state['sequence']||($package['domain']??null)!==($d['domain']??null)||!PosUpdateTrustStore::hasObservedApplication($root.'/control/update-trust',$d['anchor_sha256'],$state['sequence'],hash('sha256',$packageRaw),time()))self::fail('Active online backup application identity not verified.');
        $manifestPath=self::file($base,'.pos-file-manifest.json');PosRelease::boundApplicationSize($manifestPath,$package);
        $manifest=json_decode(PosUpdateTrust::read($manifestPath,16*1024*1024),true,32,JSON_THROW_ON_ERROR);
        foreach([$contract,'app/Libraries/OnlineBackupMediaLock.php','app/Controllers/Items.php','app/Controllers/Config.php','app/Libraries/SafeMedia.php'] as $path){
            $file=self::file($base,$path);$entry=$manifest['files'][$path]??null;
            if(!is_array($entry)||$entry['bytes']!==filesize($file)||!hash_equals($entry['sha256'],self::sha($file)))self::fail('Online backup contract file differs from signed inventory.');
        }
        return true;
    }

    private static function onlineDb(string $env,string $database): mysqli
    {
        // Read only canonical native runtime credentials. Never print credentials,
        // connection errors or the contents of the environment in a receipt.
        $keys=['hostname','port','database','username','password','dbdriver'];$values=[];
        foreach(preg_split('/\r\n|\r|\n/',file_get_contents($env)) as $line){
            if(!preg_match('/^\s*database\.default\.([a-zA-Z]+)\s*=\s*(.*?)\s*$/D',$line,$m))continue;
            $key=strtolower($m[1]);if(!in_array($key,$keys,true))continue;
            if(isset($values[$key]))self::fail('Duplicate native database setting.');
            $value=$m[2];if(preg_match('/\A\x27([^\x27]*)\x27\z/D',$value,$quoted))$value=$quoted[1];$values[$key]=$value;
        }
        if(count($values)!==count($keys)||$values['hostname']!=='127.0.0.1'||$values['database']!==$database||$values['dbdriver']!=='MySQLi'||!preg_match('/\A(?:pos_app|pos_run_[a-f0-9]{12})\z/D',$values['username'])||!preg_match('/\A[a-f0-9]{64}\z/D',$values['password'])||!preg_match('/\A\d{4,5}\z/D',$values['port'])||(int)$values['port']<1024||(int)$values['port']>65535)self::fail('Expected restricted native local database configuration.');
        $stage='driver';
        try{
            // Do not inherit a platform's mysqli report-mode setting. Every
            // failed driver operation must raise an error, never a false result.
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $db=mysqli_init();
            if(!$db instanceof mysqli)self::fail('Database driver unavailable.');
            $stage='connect';
            if(!$db->options(MYSQLI_OPT_CONNECT_TIMEOUT,7)||!$db->real_connect('127.0.0.1',$values['username'],$values['password'],$database,(int)$values['port']))self::fail('Database connection failed.');
            $stage='charset';
            if(!$db->set_charset('utf8mb4'))self::fail('Database charset failed.');
            $stage='identity';
            $identity=$db->query('SELECT CURRENT_USER() AS account, DATABASE() AS schema_name, CURRENT_ROLE() AS active_role')->fetch_assoc();
            if($identity['account']!==$values['username'].'@127.0.0.1'||$identity['schema_name']!==$database||$identity['active_role']!==null)self::fail('Unexpected effective runtime identity.');
            // Match only schema-wide grants for this exact restricted account.
            // Underscores in schema grants are SQL wildcards unless escaped.
            // Neither broader grant patterns nor additional privileges/roles
            // are accepted just because the active database is accessible.
            $stage='grant_query';
            $db->query('SET SESSION sql_quote_show_create=1');
            $grants=$db->query('SHOW GRANTS');
            $stage='grant_policy';
            self::assertOnlineGrants(array_map(static fn($row)=>array_values($row)[0],$grants->fetch_all(MYSQLI_ASSOC)),$database,$values['username']);
            return $db;
        }catch(Throwable $error){
            if(isset($db)&&$db instanceof mysqli)try{$db->close();}catch(Throwable){}
            // The stage and numeric database error code are safe to report;
            // raw SQL errors/SHOW GRANTS can expose credentials or hashes.
            $code=$error instanceof mysqli_sql_exception?' (database error '.(int)$error->getCode().')':'';
            self::fail('Restricted backup database verification failed at '.$stage.$code.'.');
        }
    }

    private static function assertOnlineGrants(array $grants,string $database,string $username): void
    {
        $allowed=['SELECT','INSERT','UPDATE','DELETE','CREATE TEMPORARY TABLES','LOCK TABLES','SHOW VIEW','EXECUTE'];
        $seen=[];
        $account="(?:'".preg_quote($username,'/')."'@'127\\.0\\.0\\.1'|`".preg_quote($username,'/')."`@`127\\.0\\.0\\.1`)";
        // Recognize the account/authentication suffix without logging or
        // interpreting its password hash. No grant/admin option is permitted.
        foreach($grants as $grant){
            if(!is_string($grant)||preg_match('/\bWITH\s+(?:GRANT|ADMIN)\s+OPTION\b/i',$grant))self::fail('Unexpected grant.');
            if(preg_match('/\AGRANT USAGE ON \*\.\* TO '.$account.'(?: IDENTIFIED (?:BY PASSWORD|VIA) .+)?\z/D',$grant))continue;
            // MariaDB's Windows ZIP bootstrap includes a built-in PUBLIC
            // role with legacy privileges restricted to test and test\_%
            // schemas. They can never match a validated pos_* schema and
            // do not count toward this runtime's own required privileges.
            // Recognize only these two exact vendor scopes and their
            // documented default privilege ceiling; reject every other
            // PUBLIC grant, and never add/rewrite any grant during backup.
            if(preg_match('/\AGRANT ([A-Z, ]+) ON `([^`]+)`\.\* TO PUBLIC\z/D',$grant,$public)){
                $vendor=['SELECT','INSERT','UPDATE','DELETE','CREATE','DROP','REFERENCES','INDEX','ALTER','CREATE TEMPORARY TABLES','LOCK TABLES','CREATE VIEW','SHOW VIEW','CREATE ROUTINE','EVENT','TRIGGER','DELETE HISTORY','SHOW CREATE ROUTINE'];
                if(!in_array($public[2],['test','test\\_%'],true))self::fail('Unexpected PUBLIC scope.');
                foreach(explode(', ',$public[1]) as $privilege)if(!in_array($privilege,$vendor,true))self::fail('Unexpected PUBLIC privilege.');
                continue;
            }
            if(!preg_match('/\AGRANT ([A-Z, ]+) ON `([^`]+)`\.\* TO '.$account.'\z/D',$grant,$m)||$m[2]!==str_replace('_','\\_',$database))self::fail('Unexpected grant scope.');
            foreach(explode(', ',$m[1]) as $privilege){
                if(!in_array($privilege,$allowed,true))self::fail('Unexpected privilege.');
                $seen[]=$privilege;
            }
        }
        foreach(['SELECT','INSERT','UPDATE','DELETE'] as $required)if(!in_array($required,$seen,true))self::fail('Runtime privileges unavailable.');
    }

    private static function assertTransactionalTables(mysqli $db): void
    {
        $row=$db->query("SELECT COUNT(*) AS tables_found,COALESCE(SUM(ENGINE IS NULL OR ENGINE <> 'InnoDB'),0) AS unsupported FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetch_assoc();
        if((int)$row['tables_found']<1||(int)$row['unsupported']!==0)self::fail('Online backup requires an entirely transactional InnoDB database.');
        $r=$db->query('SELECT COUNT(*) AS n FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()')->fetch_assoc();
        if((int)$r['n']!==0)self::fail('Unreviewed persistent database routines prevent online backup.');
    }

    /**
     * The database lease blocks only media mutation and app migration, not sales.
     * The native caller holds the protected update-operation lock for the entire
     * operation. The database dump uses the existing single-transaction primitive.
     */
    public static function captureOnline(string $installation,string $dump,string $clientOptions,string $work,string $output,string $keyPath): array
    {
        $root=realpath($installation)?:self::fail('Installation unavailable.');
        $state=self::installed($root);
        if(!self::onlineContract($root))self::fail('Compatible signed application required for online backup.');
        $env=self::file($root,'config/app/.env');$envHash=self::sha($env);
        $installedHash=self::sha(self::file($root,'control/installed.json'));$database=$state['database'];
        $db=self::onlineDb($env,$database);$locks=['epro_pos_media_v1_'.md5($database),'ospos_migrations_'.md5($database)];
        $stage=null;$connection=$db->thread_id;
        try{
            // The names are derived from the validated installed database, not from input SQL.
            foreach($locks as $name){
                $row=$db->query("SELECT GET_LOCK('$name',0) AS acquired")->fetch_assoc();
                if((int)$row['acquired']!==1)return ['state'=>'deferred_busy','integrity_verified'=>false];
            }
            self::assertTransactionalTables($db);
            $assertLease=static function()use($db,$locks,$connection,$env,$envHash,$root,$installedHash):void{
                if($db->thread_id!==$connection||!hash_equals($envHash,self::sha($env))||!hash_equals($installedHash,self::sha(self::file($root,'control/installed.json'))))self::fail('Online backup identity changed.');
                foreach($locks as $name){
                    $row=$db->query("SELECT IS_USED_LOCK('$name') = CONNECTION_ID() AS held")->fetch_assoc();
                    if((int)$row['held']!==1)self::fail('Online backup lease lost.');
                }
                self::assertTransactionalTables($db);
            };
            $assertLease();
            $stage=$work.'/database-snapshots';if(!mkdir($stage,0700))self::fail('Cannot create private online snapshot.');
            $snapshot=PosDatabaseSnapshot::capture($dump,$clientOptions,$database,$stage,self::RETENTION_RESERVE);
            $assertLease();
            $result=self::capture($root,$snapshot['snapshot'],$output,$keyPath,$assertLease);
            return $result+['state'=>'online_backup_verified','scope'=>'full_transactional_online','sales_interrupted'=>false];
        }finally{
            // Closing the nonpersistent connection releases both named leases,
            // even if the dump or verification throws. Never close any shift.
            try{$db->close();}catch(Throwable){}
            if($stage!==null)self::removeTree($stage);
        }
    }
    /** Caller holds closed maintenance, or provides the private online lease check. */
    public static function capture(string $installation,string $snapshot,string $output,string $keyPath,?callable $onlineGuard=null):array{
        $root=realpath($installation)?:self::fail('Installation unavailable.');$out=realpath($output)?:self::fail('Private backup directory must already exist.');$snapshot=realpath($snapshot)?:self::fail('DB snapshot unavailable.');
        $key=self::key($keyPath);$state=self::installed($root);$db=PosDatabaseSnapshot::verify($snapshot);
        if($db['database']!==$state['database'])self::fail('DB snapshot belongs to another generation.');
        $files=['database/database.sql'=>self::file($snapshot,'database.sql'),'database/manifest.json'=>self::file($snapshot,'manifest.json')];
        foreach(['config/app/.env','config/apache/httpd.conf','config/php/php.ini','config/db/my.ini','config/admin/root-client.ini','control/installed.json','trust/release-public.pem'] as $p)$files[$p]=self::file($root,$p);
        foreach(['control/lan-state.json','control/update-trust.json','config/apache/lan-enabled.flag','config/tls/active/ca.pem','config/tls/active/ca.crt','config/tls/active/server.pem','config/tls/active/server-key.pem','config/tls/active/server.csr'] as $p)if(is_file($root.'/'.$p))$files[$p]=self::file($root,$p);
        foreach(['media','writable/uploads','management'] as $p)self::directoryFiles($root,$p,$p,$files);
        if(isset($files['control/update-trust.json'])){
            $pointer=json_decode(file_get_contents($files['control/update-trust.json']),true,16,JSON_THROW_ON_ERROR);
            if(isset($pointer['manager_release'])){
                if(!is_string($pointer['manager_release'])||!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+-[a-f0-9]{40}\z/D',$pointer['manager_release']))self::fail('Invalid backup manager pointer.');
                self::directoryFiles($root,'bootstrap','bootstrap',$files);
                self::directoryFiles($root,'managers/'.$pointer['manager_release'],'manager',$files);
            }
        }
        $rel='releases/'.$state['release'];$generation=realpath($root.'/'.$rel)?:self::fail('Active release missing.');if(is_link($root.'/'.$rel)||!str_starts_with(str_replace('\\','/',$generation),str_replace('\\','/',$root).'/releases/'))self::fail('Active release outside installation.');
        foreach(['app','public','vendor'] as $p)self::directoryFiles($generation,$p,'release/'.$p,$files);
        foreach(['spark','composer.json','composer.lock','LICENSE','.env.example'] as $p)$files['release/'.$p]=self::file($generation,$p);
        $v2=is_file($generation.'/.pos-package-envelope.json')||is_file($generation.'/.pos-file-manifest.json');
        if($v2&&!isset($files['control/update-trust.json']))self::fail('Missing protected update trust descriptor for active application.');
        if($v2&&(is_file($generation.'/.release-manifest.json')||is_file($generation.'/.release-manifest.sig')))self::fail('Mixed legacy and independent release markers.');
        $markers=$v2?['.pos-file-manifest.json','.pos-package-envelope.json']:['.release-manifest.json','.release-manifest.sig'];
        foreach($markers as $p)$files['release/'.$p]=self::file($generation,$p);
        // The protected monotonic trust journal is NOT restored from an app
        // backup. Active signed envelope/manifest and anchor descriptor are
        // encrypted evidence for an independent forward recovery procedure.
        if(count($files)>self::MAX_FILES)self::fail('Excessive backup file count.');ksort($files,SORT_STRING);
        if($onlineGuard!==null){
            // Bound the worst-case disk used by ZIP, encrypted and verification
            // copies before writing any archive, leaving space for live sales.
            $input=0;foreach($files as $file){$bytes=filesize($file);if($bytes===false||($input+=$bytes)>self::MAX_BYTES)self::fail('Online backup size limit exceeded.');}
            self::requireSpace($out,self::RETENTION_RESERVE+4*$input+128*1024*1024);
            $onlineGuard();
        }
        $id=gmdate('Ymd-His').'-'.bin2hex(random_bytes(8));$tmp=$out.'/.backup-'.$id;$target=$out.'/'.$id.'.posbackup';if(!mkdir($tmp,0700))self::fail('Cannot create private backup staging.');
        $zip=new ZipArchive();$open=false;
        try{
            if($zip->open($tmp.'/payload.zip',ZipArchive::CREATE|ZipArchive::EXCL)!==true)self::fail('Cannot build backup archive.');$open=true;
            $manifest=['format'=>1,'snapshot_id'=>$id,'database'=>$state['database'],'release'=>$state['release'],'created_utc'=>gmdate('c'),'files'=>[]];$total=0;$seen=[];
            foreach($files as $path=>$file){self::path($path);if(!self::allowed($path)||isset($seen[strtolower($path)]))self::fail('Duplicate or forbidden backup path.');$seen[strtolower($path)]=true;$bytes=filesize($file);if($bytes===false||($total+=$bytes)>self::MAX_BYTES)self::fail('Backup size limit exceeded.');$manifest['files'][$path]=['bytes'=>$bytes,'sha256'=>self::sha($file)];if(!$zip->addFile($file,$path))self::fail('Cannot add backup file.');$zip->setExternalAttributesName($path,ZipArchive::OPSYS_UNIX,0100600<<16);}
            if(!$zip->addFromString('backup-manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES))||!$zip->close())self::fail('Cannot finalize backup.');$open=false;
            self::encrypt($tmp.'/payload.zip',$tmp.'/encrypted.posbackup',$key);
            self::decrypt($tmp.'/encrypted.posbackup',$tmp.'/check.zip',$key);$verified=self::inspect($tmp.'/check.zip',null);
            if($onlineGuard!==null)$onlineGuard();
            if(file_exists($target)||!rename($tmp.'/encrypted.posbackup',$target))self::fail('Cannot publish encrypted complete backup.');
            return ['backup'=>$target,'sha256'=>self::sha($target),'database'=>$verified['database'],'release'=>$verified['release'],'files'=>count($verified['files']),'encrypted'=>true,'integrity_verified'=>true,'restore_verified'=>false];
        }finally{if($open)$zip->close();foreach(['payload.zip','encrypted.posbackup','check.zip'] as $p)if(is_file($tmp.'/'.$p))@unlink($tmp.'/'.$p);@rmdir($tmp);sodium_memzero($key);}
    }
    private static function encrypt(string $src,string $dst,string $key):void{
        $in=fopen($src,'rb');$out=fopen($dst,'xb');if(!$in||!$out)self::fail('Cannot open encryption streams.');
        try{[$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);self::writeAll($out,self::MAGIC.$header);
            while(!feof($in)){$chunk=fread($in,self::CHUNK);if($chunk===false)self::fail('Cannot read archive.');if($chunk==='')break;$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$chunk);self::writeAll($out,pack('N',strlen($cipher)).$cipher);}
            $final=sodium_crypto_secretstream_xchacha20poly1305_push($state,'','',SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);self::writeAll($out,pack('N',strlen($final)).$final);if(!fflush($out))self::fail('Cannot persist encrypted backup.');
        }finally{fclose($in);fclose($out);}
    }
    private static function decrypt(string $src,string $dst,string $key,int $reserve=0):void{
        if(!is_file($src)||is_link($src)||filesize($src)>self::MAX_BYTES+1024*1024)self::fail('Invalid encrypted backup.');
        $in=fopen($src,'rb');$out=fopen($dst,'xb');if(!$in||!$out)self::fail('Cannot open recovery streams.');
        try{if(self::readExactly($in,strlen(self::MAGIC))!==self::MAGIC)self::fail('Unrecognized encrypted backup.');$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull(self::readExactly($in,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES),$key);$total=0;$final=false;
            while(!$final){$size=unpack('N',self::readExactly($in,4))[1];if($size<SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES||$size>self::CHUNK+SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)self::fail('Invalid encrypted frame.');$data=sodium_crypto_secretstream_xchacha20poly1305_pull($state,self::readExactly($in,$size));if($data===false)self::fail('Wrong recovery key or altered encrypted backup.');[$plain,$tag]=$data;if(($total+=strlen($plain))>self::MAX_BYTES)self::fail('Decrypted backup too large.');if($reserve>0)self::requireSpace(dirname($dst),$reserve+strlen($plain));self::writeAll($out,$plain);if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL)$final=true;}
            if(fread($in,1)!=='')self::fail('Trailing encrypted backup bytes.');
        }finally{fclose($in);fclose($out);}
    }
    private static function inspect(string $archive,?string $dest):array{
        $zip=new ZipArchive();if($zip->open($archive,ZipArchive::RDONLY)!==true)self::fail('Invalid decrypted archive.');
        try{$index=$zip->locateName('backup-manifest.json');$stat=$index===false?false:$zip->statIndex($index);if(!$stat||$stat['size']>20*1024*1024)self::fail('Invalid encrypted backup manifest.');$json=$zip->getFromIndex($index);if($json===false)self::fail('Cannot read manifest.');$m=json_decode($json,true,32,JSON_THROW_ON_ERROR);
            if(!is_array($m)||($m['format']??null)!==1||!is_array($m['files']??null)||count($m['files'])>self::MAX_FILES||$zip->numFiles!==count($m['files'])+1||!isset($m['files']['database/database.sql'],$m['files']['control/installed.json']))self::fail('Invalid backup inventory.');
            $seen=[];$total=0;
            for($i=0;$i<$zip->numFiles;$i++){$s=$zip->statIndex($i);$p=$s['name']??'';if($p==='backup-manifest.json')continue;self::path($p);if(!self::allowed($p)||isset($seen[strtolower($p)])||!isset($m['files'][$p]))self::fail('Unsafe or unexpected recovery path.');$seen[strtolower($p)]=true;$e=$m['files'][$p];if(!is_int($e['bytes']??null)||$e['bytes']<0||$e['bytes']!==$s['size']||($total+=$e['bytes'])>self::MAX_BYTES||!is_string($e['sha256']??null))self::fail('Invalid recovery file metadata.');
                $z=$zip->getStream($p);if(!$z)self::fail('Cannot read recovery payload.');$o=null;$h=hash_init('sha256');$n=0;try{if($dest!==null){$target=$dest.'/'.$p;$parent=dirname($target);if(!is_dir($parent)&&!mkdir($parent,0700,true))self::fail('Cannot create recovery folder.');$o=fopen($target,'xb');if(!$o)self::fail('Refusing to overwrite recovery file.');}while(!feof($z)){$chunk=fread($z,65536);if($chunk===false)self::fail('Cannot read recovery file.');$n+=strlen($chunk);if($n>$e['bytes'])self::fail('Recovery file too large.');hash_update($h,$chunk);if(is_resource($o))self::writeAll($o,$chunk);}if($n!==$e['bytes']||!hash_equals($e['sha256'],hash_final($h)))self::fail('Recovery file checksum mismatch.');}finally{fclose($z);if(is_resource($o))fclose($o);}}
            if(count($seen)!==count($m['files']))self::fail('Missing recovery files.');if($dest!==null)file_put_contents($dest.'/backup-manifest.json',$json);
            return $m;
        }finally{$zip->close();}
    }
    /** A verification must never consume the reserve needed by the live store. */
    public static function retentionSpaceRequired(int $encryptedBytes):int{
        if($encryptedBytes<=0||$encryptedBytes>self::MAX_BYTES+1024*1024)self::fail('Invalid retention backup size.');
        // Encrypted frames are larger than their plaintext ZIP. The compressed
        // ZIP is the only temporary file; payloads are hash-checked in streams.
        return self::RETENTION_RESERVE+$encryptedBytes;
    }
    private static function requireSpace(string $path,int $required):void{
        $free=disk_free_space($path);
        if($free===false||$free<$required)self::fail('Insufficient independent backup verification capacity; no retirement allowed.');
    }
    public static function verifyForRetention(string $backup,string $keyPath,string $workDirectory):array{
        $work=realpath($workDirectory);
        if($work===false||!is_dir($work)||is_link($workDirectory)||!is_file($backup)||is_link($backup))self::fail('Protected retention verification workspace and regular backup required.');
        $bytes=filesize($backup);if(!is_int($bytes))self::fail('Cannot measure encrypted backup.');
        self::requireSpace($work,self::retentionSpaceRequired($bytes));
        $hash=self::sha($backup);$key=self::key($keyPath);
        $tmp=$work.'/.retention-verify-'.bin2hex(random_bytes(10));
        $created=false;
        try{
            if(!mkdir($tmp,0700))self::fail('Cannot establish protected backup verification directory.');
            $created=true;
            self::decrypt($backup,$tmp.'/payload.zip',$key,self::RETENTION_RESERVE);
            $manifest=self::inspect($tmp.'/payload.zip',null);
            if(!hash_equals($hash,self::sha($backup)))self::fail('Encrypted backup changed during retirement verification.');
            return ['backup_sha256'=>$hash,'files'=>count($manifest['files']),'integrity_verified'=>true,'restore_verified'=>false,'active_changed'=>false];
        }finally{
            sodium_memzero($key);
            if($created){
                self::removeTree($tmp);
                if(file_exists($tmp)||is_link($tmp))self::fail('Protected verification scratch cleanup incomplete; no retirement allowed.');
            }
        }
    }
    public static function restoreStage(string $backup,string $keyPath,string $destination):array{
        if(file_exists($destination)||is_link($destination)||!is_dir(dirname($destination)))self::fail('Restore requires a new isolated directory.');$parent=realpath(dirname($destination))?:self::fail('Invalid recovery parent.');$tmp=$parent.'/.restore-'.bin2hex(random_bytes(10));if(!mkdir($tmp,0700))self::fail('Cannot create private recovery work directory.');$key=self::key($keyPath);
        try{self::decrypt($backup,$tmp.'/payload.zip',$key);$payload=$tmp.'/payload';mkdir($payload,0700);$manifest=self::inspect($tmp.'/payload.zip',$payload);if(file_exists($destination)||!rename($payload,$destination))self::fail('Cannot publish isolated recovery files.');return ['stage'=>$destination,'database'=>$manifest['database'],'release'=>$manifest['release'],'files'=>count($manifest['files']),'active_changed'=>false];}
        finally{sodium_memzero($key);self::removeTree($tmp);}
    }
    private static function removeTree(string $dir):void{if(!is_dir($dir)||is_link($dir))return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $p){if($p->isDir()&&!$p->isLink())@rmdir($p->getPathname());else @unlink($p->getPathname());}@rmdir($dir);}
}
