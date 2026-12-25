<?php

declare(strict_types=1);
require_once __DIR__.'/PosManagerRelease.php';
require_once __DIR__.'/PosApplicationPackage.php';

/**
 * Fixed bootstrap control: one atomic descriptor is both manager pointer and
 * installed manager sequence. No manager update mutates DB, services or LAN.
 * Native launcher holds the shared maintenance lock and checks ACL/reparse.
 */
final class PosManagerControl
{
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function write(string $path,string $raw):void{
        if(file_exists($path)||is_link($path))self::fail('Refusing manager control overwrite.');
        $f=fopen($path,'xb');if(!$f)self::fail('Cannot create manager control record.');
        try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||(function_exists('fsync')&&!fsync($f)))self::fail('Cannot persist manager control record.');}finally{fclose($f);}
    }
    private static function read(string $p):array{return PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($p,1024*1024),1024*1024);}
    private static function root(string $installation):string{
        if(is_link($installation)||($root=realpath($installation))===false||!is_dir($root.'/control')||is_link($root.'/control'))self::fail('Unsafe installation control root.');
        return $root;
    }
    private static function locked(string $root,callable $fn):array{
        $path=$root.'/control/.manager-pointer.lock';if(is_link($path))self::fail('Unsafe manager lock.');
        $lock=fopen($path,'c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))self::fail('Manager pointer busy.');
        try{return $fn();}finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private static function installed(string $root,array $d,int $schema):array{
        $state=json_decode(PosUpdateTrust::read($root.'/control/installed.json',65536),true,16,JSON_THROW_ON_ERROR);
        if(($state['state']??null)!=='ready_local_only'||!is_int($state['sequence']??null)||($state['schema_version']??$d['initial_schema_version'])!==$schema||isset($state['trust_domain'])&&$state['trust_domain']!==$d['domain'])self::fail('Installed generation/schema identity differs.');
        return ['domain'=>$d['domain'],'platform'=>'windows','architecture'=>'x64','manager_version'=>$d['manager_version'],'runtime_versions'=>$d['runtime_versions'],
            'schema_version'=>$schema,'sequences'=>['application'=>$state['sequence'],'manager'=>$d['manager_sequence'],'runtime'=>$d['runtime_sequence'],'installer'=>$d['installer_sequence']]];
    }
    private static function descriptor(string $root):array{
        $d=self::read($root.'/control/update-trust.json');
        if(($d['format']??null)!==1||!in_array($d['domain']??null,['beta','stable'],true)||!is_string($d['anchor_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$d['anchor_sha256'])||!is_int($d['manager_sequence']??null)||$d['manager_sequence']<1||!is_string($d['manager_release']??null)||!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+-[a-f0-9]{40}\z/D',$d['manager_release']))self::fail('Missing or unsafe committed manager pointer.');
        return $d;
    }
    private static function pointer(string $root,array $d):array{
        $p=PosManagerRelease::verifyTree($root.'/managers/'.$d['manager_release'],$d['manager_manifest_sha256'],$d['manager_package_sha256']);
        if($p['id']!==$d['manager_release']||$p['version']!==$d['manager_version']||$p['sequence']!==$d['manager_sequence'])self::fail('Committed manager pointer identity mismatch.');
        return array_replace($p,['active'=>true,'domain'=>$d['domain'],'anchor_sha256'=>$d['anchor_sha256']]);
    }
    public static function current(string $installation):array{
        $root=self::root($installation);return self::locked($root,static fn()=>self::pointer($root,self::descriptor($root)));
    }
    /** Bootstrap uses one caller-provided independently pinned root, only on
     * fresh gen1. There is no legacy trust migration endpoint. */
    public static function bootstrap(string $installation,string $rootRaw,string $anchor,string $domain,array $runtime,int $schema,string $delivery,int $now):array{
        $r=self::root($installation);return self::locked($r,static function()use($r,$rootRaw,$anchor,$domain,$runtime,$schema,$delivery,$now):array{
            $state=json_decode(PosUpdateTrust::read($r.'/control/installed.json',65536),true,16,JSON_THROW_ON_ERROR);
            if(($state['sequence']??null)!==1||isset($state['trust_domain'])||file_exists($r.'/control/update-trust.json')||!in_array($domain,['beta','stable'],true))self::fail('Independent manager bootstrap allowed only on fresh installation.');
            PosUpdateTrust::bootstrap($rootRaw,$anchor,$domain,$now);
            $d=['format'=>1,'domain'=>$domain,'anchor_sha256'=>$anchor,'manager_version'=>'0.0.0','manager_sequence'=>0,
                'runtime_versions'=>$runtime,'runtime_sequence'=>1,'installer_sequence'=>1,'initial_schema_version'=>$schema];
            $initial=$r.'/control/manager-bootstrap.json';$raw=PosUpdateTrust::canonical($d);
            if(file_exists($initial)){
                if(PosUpdateTrust::read($initial,65536)!==$raw)self::fail('Interrupted bootstrap identity differs; review instead of replacing trust.');
            }else self::write($initial,$raw);
            $trust=$r.'/control/update-trust';
            if(!is_dir($trust))PosUpdateTrustStore::initialize($trust,$rootRaw,$anchor,$domain,$now);
            else PosUpdateTrustStore::status($trust,$anchor,$now);
            foreach([$r.'/control/update-candidates',$r.'/control/runtime-candidates',$r.'/managers'] as $path){if(is_link($path)||(!is_dir($path)&&!mkdir($path,0700)))self::fail('Cannot provision protected manager storage.');}
            return self::prepareLocked($r,$d,$delivery,$schema,$now,true);
        });
    }
    /** Fixed bootstrap read-only discovery before network payload or USB import.
     * A download is verified independently; only prepare writes the candidate and
     * advances package observation, and only commit can change the active pointer. */
    public static function preview(string $installation,string $catalog,string $package,string $manifest,?string $archive,int $schema,int $now):array{
        $r=self::root($installation);return self::locked($r,static function()use($r,$catalog,$package,$manifest,$archive,$schema,$now):array{
            $d=self::descriptor($r);self::pointer($r,$d);
            foreach(['manager-pending.json','runtime-pending.json','lan-pending.json','backup-pending.json','update-lan-continuation.json','FAILED.json'] as $f){
                if(file_exists($r.'/control/'.$f)||is_link($r.'/control/'.$f))self::fail('Recover interrupted maintenance before manager preview.');
            }
            if(file_exists($r.'/config/apache/update-block.flag')||is_link($r.'/config/apache/update-block.flag'))self::fail('Active maintenance gate.');
            $signedPackage=PosUpdateTrust::read($package);$signedCatalog=PosUpdateTrust::read($catalog);
            $x=PosUpdateTrustStore::previewManager($r.'/control/update-trust',$d['anchor_sha256'],$signedCatalog,$signedPackage,self::installed($r,$d,$schema),$manifest,$archive,$now);
            $p=$x['package'];
            return ['state'=>$x['payload_verified']?'verified_download':'manager_offer','package_type'=>'manager','id'=>$p['release_id'],'version'=>$p['version'],'sequence'=>$p['sequence'],'notes'=>$p['notes'],'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256'],'envelope_sha256'=>hash('sha256',$signedPackage),'expanded_bytes'=>$x['expanded_bytes'],'active'=>false,'payload_verified'=>$x['payload_verified']];
        });
    }
    public static function prepare(string $installation,string $delivery,int $schema,int $now):array{
        $r=self::root($installation);return self::locked($r,static function()use($r,$delivery,$schema,$now):array{
            $d=self::descriptor($r);self::pointer($r,$d);return self::prepareLocked($r,$d,$delivery,$schema,$now,false);
        });
    }
    private static function prepareLocked(string $r,array $d,string $delivery,int $schema,int $now,bool $initial):array{
        if(file_exists($r.'/control/manager-pending.json')||file_exists($r.'/control/runtime-pending.json'))self::fail('Recover pending manager/runtime pointer transaction before another update.');
        $b=PosApplicationPackage::bundle($delivery);
        $result=PosUpdateTrustStore::prepareManager($r.'/control/update-trust',$d['anchor_sha256'],$b['catalog'],$b['package'],self::installed($r,$d,$schema),$b['archive'],$b['manifest'],$r.'/managers',$now);
        $p=$result['candidate'];
        $next=$d;$next['manager_sequence']=$p['sequence'];$next['manager_version']=$p['version'];$next['manager_release']=$p['id'];$next['manager_manifest_sha256']=$p['manifest_sha256'];$next['manager_package_sha256']=$p['package_sha256'];
        $id=bin2hex(random_bytes(16));$work=$r.'/control/manager-work-'.$id;if(!mkdir($work,0700))self::fail('Cannot create manager transaction work.');
        self::write($work.'/catalog.json',$b['catalog']);self::write($work.'/package.json',$b['package']);
        $pending=['format'=>1,'transaction'=>$id,'initial'=>$initial,'original_sha256'=>hash('sha256',PosUpdateTrust::canonical($d)),'next'=>$next,
            'next_sha256'=>hash('sha256',PosUpdateTrust::canonical($next)),'catalog_sha256'=>hash('sha256',$b['catalog']),'package_sha256'=>hash('sha256',$b['package'])];
        self::write($r.'/control/manager-pending.json',PosUpdateTrust::canonical($pending));
        return ['transaction'=>$id,'candidate'=>$p,'initial'=>$initial,'active'=>false];
    }
    private static function pending(string $r):array{
        $p=self::read($r.'/control/manager-pending.json');
        if(($p['format']??null)!==1||!preg_match('/\A[a-f0-9]{32}\z/D',$p['transaction']??'')||!is_bool($p['initial']??null)||!is_array($p['next']??null)||hash('sha256',PosUpdateTrust::canonical($p['next']))!==($p['next_sha256']??null))self::fail('Invalid pending manager transaction.');
        return $p;
    }
    private static function finish(string $r,array $p,string $outcome):array{
        $work=$r.'/control/manager-work-'.$p['transaction'];
        $path=$r.'/control/manager-pending.json';$target=$work.'/'.$outcome.'.json';
        if(file_exists($target)||!rename($path,$target))self::fail('Cannot retain manager outcome record.');
        return ['transaction'=>$p['transaction'],'state'=>$outcome];
    }
    public static function commit(string $installation,string $transaction,int $schema,int $now):array{
        $r=self::root($installation);return self::locked($r,static function()use($r,$transaction,$schema,$now):array{
            $p=self::pending($r);if($p['transaction']!==$transaction)self::fail('Wrong manager transaction.');
            $d=$p['initial']?self::read($r.'/control/manager-bootstrap.json'):self::descriptor($r);
            if(hash('sha256',PosUpdateTrust::canonical($d))!==$p['original_sha256'])self::fail('Manager original pointer changed.');
            $work=$r.'/control/manager-work-'.$transaction;
            // Native launcher must parse/lint the verified candidate and record
            // the exact manifest hash before asking fixed bootstrap to commit.
            $health=self::read($work.'/health.json');
            if(($health['verified']??null)!==true||($health['manifest_sha256']??null)!==$p['next']['manager_manifest_sha256'])self::fail('Manager health proof missing or mismatched.');
            $cat=PosUpdateTrust::read($work.'/catalog.json');$pkg=PosUpdateTrust::read($work.'/package.json');
            if(hash('sha256',$cat)!==$p['catalog_sha256']||hash('sha256',$pkg)!==$p['package_sha256'])self::fail('Pending signed manager material changed.');
            $v=PosUpdateTrustStore::recheckManager($r.'/control/update-trust',$d['anchor_sha256'],$cat,$pkg,self::installed($r,$d,$schema),$r.'/managers',$now);
            if($v['candidate']['id']!==$p['next']['manager_release'])self::fail('Manager recheck differs from next pointer.');
            $temp=$r.'/control/.manager-pointer-'.$transaction;$path=$r.'/control/update-trust.json';
            self::write($temp,PosUpdateTrust::canonical($p['next']));
            if(($p['initial']&&file_exists($path))||!rename($temp,$path))self::fail('Atomic manager pointer switch failed.');
            // Pointer is commit boundary. Recovery never blindly downgrades.
            return self::finish($r,$p,'committed')+['manager'=>self::pointer($r,$p['next'])];
        });
    }
    public static function recover(string $installation):array{
        $r=self::root($installation);return self::locked($r,static function()use($r):array{
            $p=self::pending($r);$file=$r.'/control/update-trust.json';
            if(is_file($file)&&hash_file('sha256',$file)===$p['next_sha256']){
                self::pointer($r,$p['next']);return self::finish($r,$p,'committed');
            }
            $old=$p['initial']?$r.'/control/manager-bootstrap.json':$file;
            if(!is_file($old)||hash_file('sha256',$old)!==$p['original_sha256']||($p['initial']&&file_exists($file)))self::fail('Unknown manager pointer; no automatic rollback.');
            if(!$p['initial'])self::pointer($r,self::descriptor($r));
            return self::finish($r,$p,'aborted');
        });
    }
}
