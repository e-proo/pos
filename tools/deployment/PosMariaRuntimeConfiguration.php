<?php

declare(strict_types=1);

/** Isolated MariaDB engine candidate configuration, never a live config edit. */
final class PosMariaRuntimeConfiguration
{
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function parse(string $raw,string $group):array{
        if(strlen($raw)>65536||str_contains($raw,"\0"))self::fail('Unrecognized protected MariaDB options.');
        $seen=false;$data=[];
        foreach(preg_split('/\r\n|\r|\n/',$raw) as $line){
            $line=trim($line);if($line===''||str_starts_with($line,'#')||str_starts_with($line,';'))continue;
            if($line==='['.$group.']'&&!$seen){$seen=true;continue;}
            if(!$seen||!preg_match('/\A([a-z][a-z0-9-]*)(?:=(.*))?\z/D',$line,$m)||array_key_exists($m[1],$data))self::fail('Unknown, duplicated or included MariaDB option.');
            $v=$m[2]??null;
            if($v!==null){if(strlen($v)>2048||preg_match('/[\x00-\x1f]/',$v))self::fail('Unrecognized MariaDB option value.');if(str_starts_with($v,'"')&&str_ends_with($v,'"'))$v=substr($v,1,-1);if(str_contains($v,'"')||str_contains($v,"'"))self::fail('Unexpected MariaDB option quoting.');}
            $data[$m[1]]=$v;
        }
        if(!$seen)self::fail('Missing isolated MariaDB option group.');
        return $data;
    }
    private static function exact(array $a,array $b):bool{ksort($a,SORT_STRING);ksort($b,SORT_STRING);return $a===$b;}
    /** Pure renderer. The client INI is private material; never print it. */
    public static function render(string $root,string $transaction,int $port,string $originalServer,string $originalClient):array{
        $root=str_replace('\\','/',$root);
        if(!preg_match('~\A[A-Za-z]:/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z~D',$root)||strlen($root)>90||!preg_match('/\A[a-f0-9]{32}\z/D',$transaction)||$port<1024||$port>65535)self::fail('Invalid isolated engine probe identity.');
        $server=self::parse($originalServer,'mariadbd');$client=self::parse($originalClient,'client');
        $oldPort=$server['port']??null;$oldPipe=$server['socket']??null;
        if(!is_string($oldPort)||!ctype_digit($oldPort)||(int)$oldPort<1024||(int)$oldPort>65535||(int)$oldPort===$port||!is_string($oldPipe)||!preg_match('/\APOS_[a-f0-9]{24}\z/D',$oldPipe))self::fail('Invalid or conflicting installed MariaDB endpoint.');
        $expected=['basedir'=>$root.'/runtime/mariadb','datadir'=>$root.'/data/mariadb','port'=>$oldPort,'bind-address'=>'127.0.0.1','skip-name-resolve'=>null,'local-infile'=>'0','skip-log-bin'=>null,'character-set-server'=>'utf8mb4','collation-server'=>'utf8mb4_unicode_ci','log-error'=>$root.'/logs/mariadb/error.log','innodb-flush-log-at-trx-commit'=>'1','secure-file-priv'=>$root.'/data/db-temp','enable-named-pipe'=>null,'socket'=>$oldPipe];
        if(!self::exact($server,$expected))self::fail('Installed MariaDB configuration differs from the reviewed canonical template; explicit migration review required.');
        $password=$client['password']??null;
        if(!is_string($password)||!preg_match('/\A[a-f0-9]{64}\z/D',$password)||!self::exact($client,['protocol'=>'pipe','socket'=>$oldPipe,'user'=>'root','password'=>$password]))self::fail('Invalid local protected administrator pipe credentials.');
        $work=$root.'/control/runtime-work-'.$transaction;$scratch=$work.'/maria-probe';
        $pipe='POS_RT_'.substr($transaction,0,24);
        $candidate=$server;
        $candidate['basedir']=$work.'/native-candidates/mariadb';
        $candidate['datadir']=$work.'/native-data/mariadb';
        $candidate['port']=(string)$port;$candidate['socket']=$pipe;$candidate['log-error']=$scratch.'/candidate-error.log';$candidate['secure-file-priv']=$scratch.'/db-temp';$candidate['pid-file']=$scratch.'/candidate.pid';
        $pathKeys=['basedir','datadir','log-error','secure-file-priv','pid-file'];
        $serverIni="[mariadbd]\n";
        foreach($candidate as $k=>$v)$serverIni.=$v===null?$k."\n":$k.'='.(in_array($k,$pathKeys,true)?'"'.$v.'"':$v)."\n";
        $clientIni="[client]\nprotocol=pipe\nsocket=$pipe\nuser=root\npassword=$password\n";
        return ['server_ini'=>$serverIni,'client_ini'=>$clientIni,'scratch'=>$scratch,'candidate_data'=>$candidate['datadir'],'candidate_binary'=>$candidate['basedir'],'port'=>$port,'pipe'=>$pipe];
    }
    private static function read(string $path):string{
        if(is_link($path)||!is_file($path)||filesize($path)>65536||($s=file_get_contents($path))===false)self::fail('Protected source configuration missing.');
        return $s;
    }
    private static function write(string $path,string $data):void{
        if(is_link($path)||file_exists($path)||!($f=fopen($path,'xb')))self::fail('Refusing to overwrite engine candidate configuration.');
        try{if(fwrite($f,$data)!==strlen($data)||!fflush($f)||(function_exists('fsync')&&!fsync($f)))self::fail('Cannot persist isolated engine configuration.');}finally{fclose($f);}
    }
    /** Native caller must hold the runtime lease and enforce the work ACL. */
    public static function stage(string $root,string $transaction,int $port):array{
        if(is_link($root)||($real=realpath($root))===false||!preg_match('/\A[a-f0-9]{32}\z/D',$transaction))self::fail('Unsafe isolated engine root.');
        $r=str_replace('\\','/',$real);
        $work=$r.'/control/runtime-work-'.$transaction;$scratch=$work.'/maria-probe';
        foreach([$r.'/control',$work,$scratch] as $dir)if(is_link($dir)||!is_dir($dir))self::fail('Missing protected engine candidate directory.');
        $p=self::render($r,$transaction,$port,self::read($r.'/config/db/my.ini'),self::read($r.'/config/admin/root-client.ini'));
        self::write($scratch.'/candidate.ini',$p['server_ini']);
        self::write($scratch.'/candidate-client.ini',$p['client_ini']);
        unset($p['server_ini'],$p['client_ini']);
        return $p+['server_config'=>$scratch.'/candidate.ini','client_config'=>$scratch.'/candidate-client.ini'];
    }
}
