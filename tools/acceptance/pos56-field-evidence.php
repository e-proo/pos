<?php

declare(strict_types=1);

/**
 * Offline evidence inventory checker. This validates the report's structure
 * and hashes, not truth, signature, reviewer authority or release permission.
 * It never reads the POS database, modifies a device or contacts a gateway.
 */
final class Pos56FieldEvidence
{
    private static function fail(string $message): never { throw new RuntimeException($message); }
    private static function digest(mixed $x): bool { return is_string($x) && preg_match('/\A[a-f0-9]{64}\z/D',$x)===1; }
    private static function fields(array $value,array $expected):bool{
        $keys=array_keys($value);sort($keys);sort($expected);return $keys===$expected;
    }
    private static function readObject(string $file,int $max=1024*1024):array{
        if(!is_file($file)||is_link($file)||filesize($file)>$max)self::fail('Evidence input must be a bounded regular file.');
        $raw=file_get_contents($file);if(!is_string($raw))self::fail('Cannot read evidence input.');
        $value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($value)||array_is_list($value))self::fail('Evidence input must be an object.');return $value;
    }
    public static function matrix(string $file):array{
        $m=self::readObject($file);
        if(!self::fields($m,['format','checks'])||$m['format']!==1||!is_array($m['checks'])||!array_is_list($m['checks'])||count($m['checks'])<20)self::fail('Invalid fixed acceptance matrix.');
        $result=[];
        foreach($m['checks'] as $c){
            if(!is_array($c)||!self::fields($c,['id','environment','expected'])||!is_string($c['id'])||!preg_match('/\A[A-Z0-9-]{3,48}\z/D',$c['id'])||isset($result[$c['id']])||!is_string($c['environment'])||!preg_match('/\A[a-z0-9_]{3,48}\z/D',$c['environment'])||!is_string($c['expected'])||trim($c['expected'])==='')self::fail('Invalid or duplicate matrix entry.');
            $result[$c['id']]=$c;
        }
        return $result;
    }
    public static function validate(string $file,string $matrixFile,string $expectedCommit,string $expectedInstallerHash,string $expectedCatalogHash):array{
        if(!preg_match('/\A[a-f0-9]{40}\z/D',$expectedCommit)||!self::digest($expectedInstallerHash)||!self::digest($expectedCatalogHash))self::fail('Independent reviewed source and package identity required.');
        $matrix=self::matrix($matrixFile);$r=self::readObject($file);
        if(!self::fields($r,['format','mode','source_commit','installer_sha256','catalog_sha256','checks'])||$r['format']!==1||!in_array($r['mode'],['field','synthetic'],true)||$r['source_commit']!==$expectedCommit||$r['installer_sha256']!==$expectedInstallerHash||$r['catalog_sha256']!==$expectedCatalogHash||!is_array($r['checks'])||!array_is_list($r['checks']))self::fail('Report identity differs from independently reviewed candidate.');
        $seen=[];$counts=['pass'=>0,'fail'=>0,'blocked'=>0,'not_run'=>0];$outstanding=[];
        foreach($r['checks'] as $c){
            if(!is_array($c)||!self::fields($c,['id','environment','status','run_or_record_id','evidence_sha256','actual'])||!is_string($c['id'])||!isset($matrix[$c['id']])||isset($seen[$c['id']]))self::fail('Unknown or duplicate acceptance check.');
            $id=$c['id'];$seen[$id]=true;$status=$c['status'];
            if($c['environment']!==$matrix[$id]['environment']||!is_string($status)||!array_key_exists($status,$counts)||!is_string($c['actual'])||strlen($c['actual'])>1800||!preg_match('//u',$c['actual']))self::fail('Wrong environment or invalid check result.');
            if(in_array($status,['pass','fail'],true)){
                if(!self::digest($c['evidence_sha256'])||!is_string($c['run_or_record_id'])||!preg_match('/\A[A-Za-z0-9._-]{3,100}\z/D',$c['run_or_record_id'])||trim($c['actual'])==='')self::fail('Executed check requires a bounded actual result and evidence identity.');
            }elseif($c['evidence_sha256']!==null||$c['run_or_record_id']!==null||trim($c['actual'])==='')self::fail('Unexecuted check requires an explicit reason, not a fabricated receipt.');
            $counts[$status]++;if($status!=='pass')$outstanding[]=$id;
        }
        foreach($matrix as $id=>$c)if(!isset($seen[$id])){$counts['not_run']++;$outstanding[]=$id;}
        sort($outstanding);
        $complete=$r['mode']==='field'&&$counts['pass']===count($matrix)&&!$outstanding;
        return ['state'=>$complete?'inventory_complete_for_independent_review':'evidence_incomplete','counts'=>$counts,'outstanding'=>$outstanding,'source_commit'=>$expectedCommit,'installer_sha256'=>$expectedInstallerHash,'catalog_sha256'=>$expectedCatalogHash,'matrix_sha256'=>hash_file('sha256',$matrixFile),'report_sha256'=>hash_file('sha256',$file),'structural_validation_only'=>true,'commercial_release_approved'=>false];
    }
}
if(PHP_SAPI==='cli'&&realpath($argv[0]??'')===__FILE__){
    try{
        if($argc!==5)throw new RuntimeException('REPORT_JSON EXPECTED_COMMIT EXPECTED_INSTALLER_SHA256 EXPECTED_CATALOG_SHA256');
        $result=Pos56FieldEvidence::validate($argv[1],dirname(__DIR__,2).'/docs/POS-56-ACCEPTANCE-MATRIX.json',$argv[2],$argv[3],$argv[4]);
        echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
        exit($result['state']==='inventory_complete_for_independent_review'?0:2);
    }catch(Throwable $e){fwrite(STDERR,'Field evidence rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid evidence input.').PHP_EOL);exit(1);}
}
