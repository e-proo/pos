<?php

declare(strict_types=1);
require_once __DIR__.'/PosDatabaseSnapshot.php';
require_once __DIR__.'/PosWindowsConfig.php';

/** Isolated candidate DB provisioning and safe MariaDB dump definer rebinding. */
final class PosCandidateDatabase
{
    private static function fail(string $m):never{throw new RuntimeException($m);}
    private static function write(string $path,string $data):void{$f=@fopen($path,'xb');if(!$f)self::fail('Refusing to overwrite candidate file.');try{if(fwrite($f,$data)!==strlen($data)||!fflush($f))self::fail('Cannot persist candidate file.');}finally{fclose($f);}}
    private static function env(string $original,array $new):string{
        $actual=[];$lines=[];$seen=[];$keys=[];foreach($new as $k=>$v)$keys[strtolower($k)]=[$k,$v];
        foreach(preg_split('/\r\n|\r|\n/',$original) as $line){if(preg_match('/^\s*([A-Za-z][A-Za-z0-9_.]*)\s*=\s*(.*)$/D',$line,$m)){$k=strtolower($m[1]);if(isset($actual[$k]))self::fail('Duplicate application environment key.');$actual[$k]=trim($m[2]," \t'\"");if(isset($keys[$k])){$lines[]=$keys[$k][0].'='.$keys[$k][1];$seen[$k]=true;continue;}}$lines[]=$line;}
        if(($actual['ci_environment']??null)!=='production'||($actual['database.default.hostname']??null)!=='127.0.0.1')self::fail('Expected a local production database.');foreach($keys as $k=>[$name,$v])if(!isset($seen[$k]))$lines[]=$name.'='.$v;return rtrim(implode("\n",$lines),"\r\n")."\n";
    }
    public static function prepare(string $originalEnv,string $directory,string $candidate,int $dbPort,int $probePort):array{
        if(!preg_match('/\Apos_candidate_([a-f0-9]{12})\z/D',$candidate,$match)||$dbPort<1024||$dbPort>65535||$probePort<1024||$probePort>65535||$dbPort===$probePort||!is_dir($directory))self::fail('Invalid isolated candidate configuration.');
        $original=file_get_contents($originalEnv);if($original===false||strlen($original)>1048576)self::fail('Active configuration unreadable.');
        if(!preg_match('/^database\.default\.database\s*=\s*[\'\"]?(pos_[a-z0-9_]{1,55})[\'\"]?\s*$/m',$original,$old)||$old[1]===$candidate)self::fail('Original database identity must be different.');
        $migration='pos_mig_'.$match[1];$runtime='pos_run_'.$match[1];$m=bin2hex(random_bytes(32));$r=bin2hex(random_bytes(32));$schema=str_replace('_','\\_',$candidate);
        $sql="CREATE DATABASE `$candidate` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nCREATE USER '$migration'@'127.0.0.1' IDENTIFIED BY '$m';\nCREATE USER '$runtime'@'127.0.0.1' IDENTIFIED BY '$r';\nGRANT ALL PRIVILEGES ON `$schema`.* TO '$migration'@'127.0.0.1';\nGRANT SELECT, INSERT, UPDATE, DELETE, CREATE TEMPORARY TABLES, LOCK TABLES, SHOW VIEW, EXECUTE ON `$schema`.* TO '$runtime'@'127.0.0.1';\n";
        $lock="ALTER USER '$migration'@'127.0.0.1' ACCOUNT LOCK;\nREVOKE ALL PRIVILEGES, GRANT OPTION FROM '$migration'@'127.0.0.1';\nGRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON `$schema`.* TO '$migration'@'127.0.0.1';\n";
        $base=['database.default.database'=>"'$candidate'"];
        $migrationEnv=self::env($original,$base+['database.default.username'=>"'$migration'",'database.default.password'=>"'$m'"]);
        $runtimeEnv=self::env($original,$base+['database.default.username'=>"'$runtime'",'database.default.password'=>"'$r'"]);
        $host="localhost,127.0.0.1,127.0.0.1:$probePort,localhost:$probePort";
        $probe=self::env($runtimeEnv,['app.baseURL'=>"'http://127.0.0.1:$probePort/'",'app.allowedHostnames'=>"'$host'",'ALLOWED_HOSTNAMES'=>"'$host'",'FORCE_HTTPS'=>'false','app.forceGlobalSecureRequests'=>'false','cookie.secure'=>'false']);
        foreach(['create.sql'=>$sql,'lock.sql'=>$lock,'migrate.env'=>$migrationEnv,'runtime.env'=>$runtimeEnv,'probe.env'=>$probe,'migration-client.ini'=>"[client]\nprotocol=tcp\nhost=127.0.0.1\nport=$dbPort\nuser=$migration\npassword=$m\n",'runtime-client.ini'=>"[client]\nprotocol=tcp\nhost=127.0.0.1\nport=$dbPort\nuser=$runtime\npassword=$r\n"] as $name=>$data)self::write($directory.'/'.$name,$data);
        return ['database'=>$candidate,'previous_database'=>$old[1],'migration_user'=>$migration,'runtime_user'=>$runtime];
    }
    public static function apache(string $root,string $release,int $port,string $output,?string $probeDirectory=null):array{
        $conf=PosWindowsConfig::apacheLocal($root,$release,$port);$root=str_replace('\\','/',$root);
        if($probeDirectory!==null){$probeDirectory=str_replace('\\','/',$probeDirectory);if(!preg_match('~\A[A-Za-z]:/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z~D',$probeDirectory)||!str_starts_with($probeDirectory,$root.'/control/updatework-'))self::fail('Invalid isolated probe directory.');
            $conf=str_replace('SetEnv OSPOS_ENV_DIR "'.$root.'/config/app"','SetEnv OSPOS_ENV_DIR "'.$probeDirectory.'/probe-config"',$conf);
            $conf=str_replace([$root.'/logs/apache/error.log',$root.'/logs/apache/access.log',$root.'/logs/apache/httpd.pid'],[$probeDirectory.'/probe-error.log',$probeDirectory.'/probe-access.log',$probeDirectory.'/probe.pid'],$conf);
            // Main maintenance marker must not prevent the independent loopback-only probe.
            $conf=str_replace($root.'/config/apache/update-block.flag',$probeDirectory.'/probe-block.flag',$conf);
        }
        self::write($output,$conf);return ['configuration_sha256'=>hash('sha256',$conf),'probe'=>$probeDirectory!==null];
    }

    /** Trusted MariaDB dump only. Rebind exactly vendor trigger definer directives; reject unsupported routines/views/events. */
    public static function rewriteDump(string $snapshot,string $destination,int $expectedTriggers):array{
        if($expectedTriggers<0||$expectedTriggers>1000)self::fail('Invalid trigger inventory.');$db=PosDatabaseSnapshot::verify($snapshot);$source=$snapshot.'/database.sql';$input=fopen($source,'rb');$output=@fopen($destination,'xb');
        if(!$input||!$output)self::fail('Cannot open new candidate dump.');$count=0;$ok=false;
        try{
            while(($line=fgets($input))!==false){
                if(preg_match('~^/\*!50003 CREATE\*/ /\*!50017 DEFINER=`[A-Za-z0-9_.-]+`@`(?:localhost|127\.0\.0\.1)`\*/ /\*!50003 TRIGGER `ospos_[A-Za-z0-9_]+`~D',$line)){
                    $line=preg_replace('~^(/\*!50003 CREATE\*/ )/\*!50017 DEFINER=`[A-Za-z0-9_.-]+`@`(?:localhost|127\.0\.0\.1)`\*/ ~','$1',$line,1,$replaced);if($line===null||$replaced!==1)self::fail('Trigger definer rewrite failed.');$count++;
                }elseif(!str_starts_with($line,'INSERT INTO ')&&preg_match('~(?:DEFINER\s*=|^\s*(?:USE\s+|CREATE\s+DATABASE|DROP\s+DATABASE|ALTER\s+DATABASE|CREATE\s+USER|DROP\s+USER|GRANT\s+|REVOKE\s+)|^/\*!50001 CREATE)~i',$line))self::fail('Unsupported or cross-database SQL in backup; candidate restore refused.');
                if(fwrite($output,$line)!==strlen($line))self::fail('Cannot write candidate dump.');
            }
            if(!feof($input)||$count!==$expectedTriggers||!fflush($output))self::fail('Source trigger inventory does not match backup or output could not flush.');$ok=true;
            return ['source_database'=>$db['database'],'rebound_triggers'=>$count,'sha256'=>hash_file('sha256',$destination)];
        }finally{fclose($input);fclose($output);if(!$ok)@unlink($destination);}
    }
}
