<?php

declare(strict_types=1);

/**
 * Local, read-only logical database reconciliation for engine maintenance.
 * Computes a SHA-256 multiset digest of complete row values rather than
 * comparing storage-engine pages or CRC32 CHECKSUM TABLE results. The same
 * reviewed SQL client must be used to measure both source and candidate.
 * No row contents, customer names, passwords, dumps or grants are returned.
 */
final class PosDatabaseLogicalFingerprint
{
    private const MAX_TABLES=1000;
    private const MAX_COLUMNS=512;
    private const MAX_ROWS=100000000;
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function ident(string $name):string{
        if(!preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$name))self::fail('Unsupported database identifier in logical fingerprint.');
        return '`'.$name.'`';
    }
    private static function client(string $path):string{
        if(is_link($path)||!is_file($path)||($real=realpath($path))===false)self::fail('Missing independently selected database client.');
        return $real;
    }
    private static function options(string $path):string{
        if(is_link($path)||!is_file($path)||($real=realpath($path))===false||filesize($real)>65536)self::fail('Missing protected database client configuration.');
        return $real;
    }
    /**
     * Execute a bounded SELECT with a streaming result. Never read or print
     * the client options (password), stderr, or any command arguments.
     */
    private static function rows(string $client,string $options,string $database,string $sql,callable $consume):void{
        if(!str_starts_with($sql,'SELECT '))self::fail('Logical fingerprint requires read-only SELECT.');
        $cmd=[$client,'--defaults-file='.$options,'--database='.$database,'--batch','--raw','--skip-column-names','--default-character-set=utf8mb4','--connect-timeout=7','--execute=SET SESSION max_statement_time=1200; '.$sql];
        $err=tmpfile();if(!$err)self::fail('Cannot create private database client error stream.');
        $pipes=[];$proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>$err],$pipes,null,null,['bypass_shell'=>true]);
        if(!is_resource($proc)){fclose($err);self::fail('Cannot start database fingerprint client.');}
        try{
            fclose($pipes[0]);unset($pipes[0]);
            while(($line=fgets($pipes[1],65536))!==false){
                if(!str_ends_with($line,"\n")&&!feof($pipes[1]))self::fail('Oversized database fingerprint record.');
                $consume(rtrim($line,"\r\n"));
            }
            if(!feof($pipes[1]))self::fail('Interrupted database fingerprint stream.');
            fclose($pipes[1]);unset($pipes[1]);
            if(proc_close($proc)!==0)self::fail('Database logical fingerprint SELECT failed.');
            $proc=null;
        }finally{
            foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
            if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
            fclose($err);
        }
    }
    /** Distinguish NULL, empty strings and every byte without escaping ambiguity. */
    private static function value(string $column):string{
        $q=self::ident($column);
        return "IF($q IS NULL,'N',CONCAT('V',HEX(CAST($q AS BINARY))))";
    }
    private static function rowHash(array $columns):string{
        if(!$columns||count($columns)>self::MAX_COLUMNS)self::fail('Unsupported database column count.');
        return "LOWER(SHA2(CONCAT_WS(CHAR(31),".implode(',',array_map(self::value(...),$columns))."),256))";
    }
    private static function digestRows(string $client,string $options,string $db,string $sql,int $limit=self::MAX_ROWS):array{
        $ctx=hash_init('sha256');$count=0;self::rows($client,$options,$db,$sql,static function(string $row)use($ctx,&$count,$limit):void{
            if(!preg_match('/\A[a-f0-9]{64}\z/D',$row)||++$count>$limit)self::fail('Invalid or oversized database fingerprint stream.');
            hash_update($ctx,$row."\n");
        });
        return ['count'=>$count,'sha256'=>hash_final($ctx)];
    }
    private static function meta(string $client,string $options,string $db,string $tableName,array $columns,string $where):array{
        $h=self::rowHash($columns);
        return self::digestRows($client,$options,$db,"SELECT $h AS row_hash FROM information_schema.".self::ident($tableName)." WHERE $where ORDER BY BINARY row_hash",1000000);
    }
    /**
     * Run only when the source's business writers are quiesced (or the
     * candidate is isolated). An online multi-query fingerprint is not a
     * transactional snapshot. Session row contents are deliberately omitted.
     */
    public static function capture(string $exe,string $config,string $database):array{
        if(!preg_match('/\Apos_[a-z0-9_]{1,55}\z/D',$database))self::fail('Invalid POS database identifier.');
        $client=self::client($exe);$options=self::options($config);$literal="'$database'";
        $tables=[];$types=[];
        self::rows($client,$options,$database,"SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=$literal ORDER BY BINARY TABLE_NAME",static function(string $line)use(&$tables,&$types):void{
            $f=explode("\t",$line);if(count($f)!==2||!preg_match('/\Aospos_[A-Za-z0-9_]{1,58}\z/D',$f[0])||$f[1]!=='BASE TABLE'||isset($types[$f[0]])||count($tables)>=self::MAX_TABLES)self::fail('Unsupported POS schema table/view inventory.');
            $tables[]=$f[0];$types[$f[0]]=true;
        });
        if(!$tables)self::fail('No POS database tables found.');
        $cross=0;
        self::rows($client,$options,$database,"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=$literal AND REFERENCED_TABLE_SCHEMA IS NOT NULL AND REFERENCED_TABLE_SCHEMA<>$literal",static function(string $n)use(&$cross):void{if(!ctype_digit($n))self::fail('Invalid foreign-key inventory.');$cross+=(int)$n;});
        if($cross!==0)self::fail('Cross-schema foreign keys require separate reviewed recovery.');
        foreach(['ROUTINES'=>['ROUTINE_SCHEMA','ROUTINE_NAME'],'EVENTS'=>['EVENT_SCHEMA','EVENT_NAME']] as $object=>[$schemaColumn,$name]){
            $count=0;self::rows($client,$options,$database,"SELECT COUNT(".self::ident($name).") FROM information_schema.".self::ident($object)." WHERE ".self::ident($schemaColumn)."=$literal",static function(string $n)use(&$count):void{if(!ctype_digit($n))self::fail('Invalid schema object inventory.');$count+=(int)$n;});
            if($count!==0)self::fail('Unreviewed routines/events prevent engine reconciliation.');
        }
        // Hash logical metadata rather than CREATE TABLE output containing
        // changing engine statistics or AUTO_INCREMENT counters.
        $schema=[
            'tables'=>self::meta($client,$options,$database,'TABLES',['TABLE_NAME','ENGINE','TABLE_COLLATION','ROW_FORMAT','CREATE_OPTIONS','AUTO_INCREMENT'],"TABLE_SCHEMA=$literal"),
            'columns'=>self::meta($client,$options,$database,'COLUMNS',['TABLE_NAME','COLUMN_NAME','ORDINAL_POSITION','COLUMN_TYPE','IS_NULLABLE','COLUMN_DEFAULT','EXTRA','CHARACTER_SET_NAME','COLLATION_NAME','GENERATION_EXPRESSION'],"TABLE_SCHEMA=$literal"),
            'indexes'=>self::meta($client,$options,$database,'STATISTICS',['TABLE_NAME','INDEX_NAME','NON_UNIQUE','SEQ_IN_INDEX','COLUMN_NAME','COLLATION','SUB_PART','INDEX_TYPE'],"TABLE_SCHEMA=$literal"),
            'constraints'=>self::meta($client,$options,$database,'TABLE_CONSTRAINTS',['TABLE_NAME','CONSTRAINT_NAME','CONSTRAINT_TYPE'],"TABLE_SCHEMA=$literal"),
            'checks'=>self::meta($client,$options,$database,'CHECK_CONSTRAINTS',['TABLE_NAME','CONSTRAINT_NAME','CHECK_CLAUSE'],"CONSTRAINT_SCHEMA=$literal"),
            'schema_defaults'=>self::meta($client,$options,$database,'SCHEMATA',['DEFAULT_CHARACTER_SET_NAME','DEFAULT_COLLATION_NAME'],"SCHEMA_NAME=$literal"),
            'server_defaults'=>self::digestRows($client,$options,$database,"SELECT LOWER(SHA2(CONCAT_WS(CHAR(31),@@GLOBAL.sql_mode,@@GLOBAL.character_set_server,@@GLOBAL.collation_server,@@GLOBAL.time_zone),256))",1),
            'constraint_columns'=>self::meta($client,$options,$database,'KEY_COLUMN_USAGE',['TABLE_NAME','CONSTRAINT_NAME','COLUMN_NAME','ORDINAL_POSITION','POSITION_IN_UNIQUE_CONSTRAINT','REFERENCED_TABLE_NAME','REFERENCED_COLUMN_NAME'],"TABLE_SCHEMA=$literal"),
            'referential'=>self::meta($client,$options,$database,'REFERENTIAL_CONSTRAINTS',['TABLE_NAME','CONSTRAINT_NAME','UNIQUE_CONSTRAINT_NAME','MATCH_OPTION','UPDATE_RULE','DELETE_RULE','REFERENCED_TABLE_NAME'],"CONSTRAINT_SCHEMA=$literal"),
            'triggers'=>self::meta($client,$options,$database,'TRIGGERS',['TRIGGER_NAME','EVENT_OBJECT_TABLE','EVENT_MANIPULATION','ACTION_ORDER','ACTION_TIMING','ACTION_STATEMENT','SQL_MODE','DEFINER','CHARACTER_SET_CLIENT','COLLATION_CONNECTION','DATABASE_COLLATION'],"TRIGGER_SCHEMA=$literal"),
        ];
        $content=[];$total=0;
        foreach($tables as $table){
            if($table==='ospos_sessions')continue;
            $columns=[];
            self::rows($client,$options,$database,"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=$literal AND TABLE_NAME='$table' ORDER BY ORDINAL_POSITION",static function(string $n)use(&$columns):void{
                self::ident($n);if(count($columns)>=self::MAX_COLUMNS||in_array($n,$columns,true))self::fail('Invalid column inventory.');$columns[]=$n;
            });
            $h=self::rowHash($columns);
            $proof=self::digestRows($client,$options,$database,"SELECT $h AS row_hash FROM ".self::ident($table)." ORDER BY BINARY row_hash");
            $content[$table]=$proof;$total+=$proof['count'];if($total>self::MAX_ROWS)self::fail('Database logical fingerprint row limit.');
        }
        // Stable order independent of physical row order, pages and indexes.
        $raw=json_encode(['schema'=>$schema,'content'=>$content],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        return ['sha256'=>hash('sha256',$raw),'schema_sha256'=>hash('sha256',json_encode($schema,JSON_THROW_ON_ERROR)),'tables'=>count($content),'triggers'=>$schema['triggers']['count'],'rows'=>$total,'session_rows_excluded'=>true,'quiesced_required'=>true];
    }
    /** Logical grants/authentication/lock evidence for installer-owned users.
     * The same database name is expected on a full engine candidate clone.
     * Returned fields contain only aggregate hashes and counts, not secrets.
     */
    public static function privileges(string $exe,string $config,string $database):array{
        if(!preg_match('/\Apos_[a-z0-9_]{1,55}\z/D',$database))self::fail('Invalid POS database identifier.');
        $client=self::client($exe);$options=self::options($config);
        $owned="User REGEXP '^(root|pos_app|pos_migrate|pos_run_[a-f0-9]{12}|pos_mig_[a-f0-9]{12})$'";
        $valueExpressions=[self::value('User'),self::value('Host')];
        foreach(['access','plugin','authentication_string','auth_or','account_locked','password_expired'] as $field){
            $value="JSON_EXTRACT(Priv,'$.".$field."')";
            $valueExpressions[]="IF($value IS NULL,'N',CONCAT('V',HEX(CAST($value AS BINARY))))";
        }
        $h="LOWER(SHA2(CONCAT_WS(CHAR(31),".implode(',',$valueExpressions)."),256))";
        $accounts=self::digestRows($client,$options,$database,"SELECT $h AS row_hash FROM mysql.global_priv WHERE $owned ORDER BY BINARY row_hash",10000);
        if(!$accounts['count'])self::fail('No installation-owned database accounts measured.');
        $grantee="GRANTEE IN (SELECT CONCAT(QUOTE(User),'@',QUOTE(Host)) FROM mysql.global_priv WHERE $owned)";
        $proof=['accounts'=>$accounts];
        foreach([
            'USER_PRIVILEGES'=>['GRANTEE','PRIVILEGE_TYPE','IS_GRANTABLE'],
            'SCHEMA_PRIVILEGES'=>['GRANTEE','TABLE_SCHEMA','PRIVILEGE_TYPE','IS_GRANTABLE'],
            'TABLE_PRIVILEGES'=>['GRANTEE','TABLE_SCHEMA','TABLE_NAME','PRIVILEGE_TYPE','IS_GRANTABLE'],
            'COLUMN_PRIVILEGES'=>['GRANTEE','TABLE_SCHEMA','TABLE_NAME','COLUMN_NAME','PRIVILEGE_TYPE','IS_GRANTABLE'],
        ] as $table=>$cols)$proof[$table]=self::meta($client,$options,$database,$table,$cols,$grantee);
        $roles=self::rowHash(['Host','User','Role','Admin_option']);
        $proof['roles']=self::digestRows($client,$options,$database,"SELECT $roles AS row_hash FROM mysql.roles_mapping WHERE $owned ORDER BY BINARY row_hash",10000);
        return ['sha256'=>hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR)),'accounts'=>$accounts['count'],'grant_records'=>array_sum(array_column(array_slice($proof,1),'count'))];
    }

}
