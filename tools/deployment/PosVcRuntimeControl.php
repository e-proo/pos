<?php

declare(strict_types=1);
require_once __DIR__.'/PosApplicationPlan.php';
require_once __DIR__.'/PosRuntimePackage.php';

/**
 * Shared Microsoft VC++ prerequisite updates are not POS service or database
 * swaps. Record intent before running the signed vendor installer, require a
 * different boot identity after a restart-required result, and never attempt
 * to uninstall/downgrade a machine-wide prerequisite.
 */
final class PosVcRuntimeControl
{
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function hash(string $s):string{return hash('sha256',$s);}
    private static function digest(mixed $s):bool{return is_string($s)&&preg_match('/\A[a-f0-9]{64}\z/D',$s)===1;}
    private static function version(mixed $s):bool{return is_string($s)&&preg_match('/\A14\.(?:0|[1-9][0-9]{0,4})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\z/D',$s)===1;}
    private static function read(string $f):string{return PosUpdateTrust::read($f,16*1024*1024);}
    private static function object(string $f):array{return PosUpdateTrust::decodeCanonical(self::read($f),16*1024*1024);}
    private static function root(string $r):string{
        if(is_link($r)||($p=realpath($r))===false||!is_dir($p.'/control')||is_link($p.'/control'))self::fail('Unsafe VC runtime installation.');
        return $p;
    }
    private static function write(string $f,string $raw):void{
        if(is_link($f)||file_exists($f)||!($h=fopen($f,'xb')))self::fail('Existing VC journal material cannot be overwritten.');
        try{if(fwrite($h,$raw)!==strlen($raw)||!fflush($h)||(function_exists('fsync')&&!fsync($h)))self::fail('VC journal not durable.');}finally{fclose($h);}
    }
    private static function publish(string $target,array $record):void{
        $raw=PosUpdateTrust::canonical($record);
        if(is_file($target)){if(self::read($target)!==$raw)self::fail('Interrupted VC event differs.');return;}
        $tmp=dirname($target).'/.vc-event-'.bin2hex(random_bytes(12));self::write($tmp,$raw);
        if(file_exists($target)||!rename($tmp,$target))self::fail('Cannot publish VC journal event.');
    }
    private static function locked(string $r,callable $f):array{
        $path=$r.'/control/.runtime-pointer.lock';if(is_link($path))self::fail('Unsafe runtime lock.');
        $h=fopen($path,'c');if(!$h||!flock($h,LOCK_EX|LOCK_NB))self::fail('Runtime transaction busy.');
        try{return $f();}finally{flock($h,LOCK_UN);fclose($h);}
    }
    private static function pending(string $r):array{
        $p=self::object($r.'/control/runtime-pending.json');
        if(($p['kind']??null)!=='vc'||($p['format']??null)!==1||!preg_match('/\A[a-f0-9]{32}\z/D',$p['transaction']??'')||!self::version($p['target']??null)||!self::digest($p['original_sha256']??null)||!self::digest($p['app_sha256']??null)||!self::digest($p['catalog_sha256']??null)||!self::digest($p['package_sha256']??null)||!self::digest($p['manifest_sha256']??null)||!self::digest($p['boot_id']??null)||!is_int($p['schema']??null)||!is_int($p['sequence']??null)||!is_string($p['candidate_id']??null))self::fail('Invalid VC pending identity.');
        return $p;
    }
    private static function work(string $r,array $p):string{
        $w=$r.'/control/runtime-work-'.$p['transaction'];
        if(!is_dir($w)||is_link($w))self::fail('Missing protected VC transaction work.');
        foreach(['original.json'=>'original_sha256','catalog.json'=>'catalog_sha256','package.json'=>'package_sha256'] as $f=>$key)if(self::hash(self::read($w.'/'.$f))!==$p[$key])self::fail('VC transaction material changed.');
        if(self::hash(self::read($r.'/control/installed.json'))!==$p['app_sha256'])self::fail('Installed application changed during prerequisite transaction.');
        return $w;
    }
    private static function measured(array $expected,array $actual):void{
        foreach(['apache','php','mariadb'] as $component)if(!is_string($expected[$component]??null)||($actual[$component]??null)!==$expected[$component])self::fail('Another native runtime version differs; prerequisite update refused.');
        if(array_diff(array_keys($actual),['apache','php','mariadb','vc'])||!array_key_exists('vc',$actual)||($actual['vc']!==null&&!self::version($actual['vc'])))self::fail('Invalid measured VC context.');
    }
    private static function x(string $r,array $p,string $w,int $now):array{
        $old=self::object($w.'/original.json');$app=json_decode(self::read($r.'/control/installed.json'),true,16,JSON_THROW_ON_ERROR);
        $context=['domain'=>$old['domain'],'platform'=>'windows','architecture'=>'x64','manager_version'=>$old['manager_version'],'runtime_versions'=>$old['runtime_versions'],'schema_version'=>$p['schema'],'sequences'=>['application'=>$app['sequence'],'manager'=>$old['manager_sequence'],'runtime'=>$old['runtime_sequence'],'installer'=>$old['installer_sequence']]];
        $verified=PosUpdateTrustStore::recheckRuntime($r.'/control/update-trust',$old['anchor_sha256'],self::read($w.'/catalog.json'),self::read($w.'/package.json'),$context,$r.'/control/runtime-candidates',$now)['candidate'];
        if($verified['id']!==$p['candidate_id']||$verified['manifest_sha256']!==$p['manifest_sha256']||$verified['package_sha256']!==$p['package_sha256']||array_keys($verified['components'])!==['vc']||$verified['components']['vc']['to']!==$p['target'])self::fail('VC signed candidate changed.');
        return ['old'=>$old,'candidate'=>$verified];
    }
    public static function preview(string $install,string $delivery,int $schema,array $measured,int $now):array{
        $b=PosApplicationPackage::bundle($delivery);
        return self::previewMetadata($install,$b['catalog'],$b['package'],$b['manifest'],$schema,$measured,$now);
    }
    public static function previewMetadata(string $install,string $catalog,string $package,string $manifest,int $schema,array $measured,int $now):array{
        $r=self::root($install);$x=PosApplicationPlan::local($r,$schema);self::measured($x['context']['runtime_versions'],$measured);
        $p=PosUpdateTrustStore::previewRuntime($x['trust'],$x['anchor'],$catalog,$package,$x['context'],self::read($manifest),$now);
        if(array_keys($p['components'])!==['vc'])self::fail('Only a signed VC prerequisite belongs to this path.');
        return ['state'=>'runtime_offer','id'=>$p['package']['release_id'],'sequence'=>$p['package']['sequence'],'version'=>$p['package']['version'],'notes'=>$p['package']['notes'],'archive_bytes'=>$p['package']['archive_bytes'],'expanded_bytes'=>$p['expanded_bytes'],'components'=>$p['components'],'required'=>$p['components']['vc']['to'],'measured'=>$measured['vc'],'active'=>false];
    }
    public static function begin(string $install,string $delivery,int $schema,array $measured,string $boot,int $now):array{
        $r=self::root($install);
        if(!self::digest($boot))self::fail('Invalid native boot identity.');
        return self::locked($r,static function()use($r,$delivery,$schema,$measured,$boot,$now):array{
            foreach(['runtime-pending.json','manager-pending.json','FAILED.json','lan-pending.json','update-lan-continuation.json','backup-pending.json'] as $f)if(file_exists($r.'/control/'.$f)||is_link($r.'/control/'.$f))self::fail('Maintenance already pending.');
            if(file_exists($r.'/config/apache/update-block.flag'))self::fail('Existing service maintenance gate.');
            foreach(glob($r.'/control/*',GLOB_ONLYDIR)?:[] as $dir)if(preg_match('/\A[a-f0-9]{32}\z/D',basename($dir))){
                if(is_link($dir))self::fail('Unsafe application journal.');$events=glob($dir.'/??????.json')?:[];sort($events,SORT_STRING);if(!$events)self::fail('Incomplete application journal.');
                $e=json_decode(self::read(end($events)),true,16,JSON_THROW_ON_ERROR);if(!in_array($e['state']??null,['committed','aborted'],true))self::fail('Application update still pending.');
            }
            $x=PosApplicationPlan::local($r,$schema);self::measured($x['context']['runtime_versions'],$measured);
            $b=PosApplicationPackage::bundle($delivery);
            // Preview first; prevent observing/staging a non-VC package on
            // the prerequisite-specific path.
            $preview=PosUpdateTrustStore::previewRuntime($x['trust'],$x['anchor'],$b['catalog'],$b['package'],$x['context'],self::read($b['manifest']),$now);
            if(array_keys($preview['components'])!==['vc'])self::fail('Only a signed VC prerequisite belongs to this path.');
            $candidate=PosUpdateTrustStore::prepareRuntime($x['trust'],$x['anchor'],$b['catalog'],$b['package'],$x['context'],$b['archive'],$b['manifest'],$r.'/control/runtime-candidates',$now)['candidate'];
            $old=self::read($r.'/control/update-trust.json');$id=bin2hex(random_bytes(16));$w=$r.'/control/runtime-work-'.$id;
            if(!mkdir($w,0700))self::fail('Cannot create VC transaction work.');
            foreach(['original.json'=>$old,'catalog.json'=>$b['catalog'],'package.json'=>$b['package']] as $name=>$raw)self::write($w.'/'.$name,$raw);
            $p=['format'=>1,'kind'=>'vc','transaction'=>$id,'schema'=>$schema,'boot_id'=>$boot,'starting_vc'=>$measured['vc'],'target'=>$candidate['components']['vc']['to'],'original_sha256'=>self::hash($old),'app_sha256'=>self::hash(self::read($r.'/control/installed.json')),'catalog_sha256'=>self::hash($b['catalog']),'package_sha256'=>$candidate['package_sha256'],'manifest_sha256'=>$candidate['manifest_sha256'],'candidate_id'=>$candidate['id'],'sequence'=>$candidate['sequence']];
            self::publish($r.'/control/runtime-pending.json',$p);
            return ['state'=>'vc_prepared','transaction'=>$id,'candidate'=>$candidate,'required'=>$p['target'],'active'=>false];
        });
    }
    public static function status(string $install,int $now):array{
        $r=self::root($install);return self::locked($r,static function()use($r,$now):array{
            $p=self::pending($r);$w=self::work($r,$p);$actual=self::hash(self::read($r.'/control/update-trust.json'));
            $next=is_file($w.'/vc-next.json')?self::hash(self::read($w.'/vc-next.json')):null;
            if($actual!==$p['original_sha256']&&$actual!==$next)self::fail('Unknown VC compatibility pointer.');
            $state=$actual===$next?'vc_committed':(is_file($w.'/vc-restart.json')?'restart_required':(is_file($w.'/vc-installing.json')?'installing':'vc_prepared'));
            return ['state'=>$state,'transaction'=>$p['transaction'],'required'=>$p['target'],'boot_id'=>$p['boot_id'],'candidate_id'=>$p['candidate_id'],'active'=>$state==='vc_committed'];
        });
    }
    /** Record the exact authorized vendor installer intent before execution. */
    public static function installing(string $install,string $id,string $boot,int $now):array{
        $r=self::root($install);return self::locked($r,static function()use($r,$id,$boot,$now):array{
            $p=self::pending($r);$w=self::work($r,$p);
            if($id!==$p['transaction']||$boot!==$p['boot_id']||is_file($w.'/vc-restart.json')||self::hash(self::read($r.'/control/update-trust.json'))!==$p['original_sha256'])self::fail('VC install intent differs or restart/commit is pending.');
            $c=self::x($r,$p,$w,$now)['candidate'];
            self::publish($w.'/vc-installing.json',['transaction'=>$id,'boot_id'=>$boot,'manifest_sha256'=>$c['manifest_sha256']]);
            return ['state'=>'installing','transaction'=>$id,'candidate'=>$c,'active'=>false];
        });
    }
    public static function installCompleted(string $install,string $id,int $exit,string $boot):array{
        $r=self::root($install);return self::locked($r,static function()use($r,$id,$exit,$boot):array{
            $p=self::pending($r);$w=self::work($r,$p);
            if($p['transaction']!==$id||!in_array($exit,[0,1638],true)||$p['boot_id']!==$boot||!is_file($w.'/vc-installing.json')||is_file($w.'/vc-restart.json'))self::fail('Invalid VC installer completion proof.');
            self::publish($w.'/vc-install-completed.json',['transaction'=>$id,'boot_id'=>$boot,'exit_code'=>$exit]);
            return ['state'=>'installed_pending_verification','transaction'=>$id,'active'=>false];
        });
    }
    public static function restartRequired(string $install,string $id,int $exit,string $boot):array{
        $r=self::root($install);return self::locked($r,static function()use($r,$id,$exit,$boot):array{
            $p=self::pending($r);$w=self::work($r,$p);
            if($p['transaction']!==$id||!in_array($exit,[3010,1641],true)||$p['boot_id']!==$boot||!is_file($w.'/vc-installing.json'))self::fail('Invalid VC restart proof.');
            self::publish($w.'/vc-restart.json',['transaction'=>$id,'boot_id'=>$boot,'exit_code'=>$exit]);
            return ['state'=>'restart_required','transaction'=>$id,'active'=>false];
        });
    }
    /** Native proof asserts the actual installed registry/DLL version and
     * healthy original services. No POS service stop, data rollback or shared
     * downgrade occurs here. */
    public static function complete(string $install,string $id,array $measured,string $boot,bool $dlls,bool $services,int $now):array{
        $r=self::root($install);return self::locked($r,static function()use($r,$id,$measured,$boot,$dlls,$services,$now):array{
            $p=self::pending($r);$w=self::work($r,$p);
            if($id!==$p['transaction']||!self::digest($boot)||!$dlls||!$services)self::fail('Actual compatible VC DLL and service evidence required.');
            $old=self::object($w.'/original.json');self::measured($old['runtime_versions'],$measured);
            if(!self::version($measured['vc'])||version_compare($measured['vc'],$p['target'],'<')||version_compare($measured['vc'],$old['runtime_versions']['vc'],'<'))self::fail('Measured prerequisite is not compatible or would downgrade.');
            if($boot===$p['boot_id']&&(is_file($w.'/vc-restart.json')||(is_file($w.'/vc-installing.json')&&!is_file($w.'/vc-install-completed.json'))))self::fail('Restart or explicit successful vendor completion required before VC compatibility commit.');
            $pointer=$r.'/control/update-trust.json';$actual=self::hash(self::read($pointer));
            $next=$old;$next['runtime_versions']['vc']=$measured['vc'];$next['runtime_sequence']=$p['sequence'];
            $next['runtime_component_proofs']['vc']=['release_id'=>$p['candidate_id'],'version'=>$measured['vc'],'manifest_sha256'=>$p['manifest_sha256'],'package_sha256'=>$p['package_sha256']];
            $bytes=PosUpdateTrust::canonical($next);
            if($actual===$p['original_sha256']){
                self::x($r,$p,$w,$now);
                self::publish($w.'/vc-next.json',$next);
                $tmp=$r.'/control/.vc-pointer-'.$id;
                if(is_file($tmp)){if(self::read($tmp)!==$bytes)self::fail('VC pointer staging differs.');}else self::write($tmp,$bytes);
                if(!rename($tmp,$pointer))self::fail('Atomic VC compatibility pointer failed.');
            }elseif($actual!==self::hash($bytes)||!is_file($w.'/vc-next.json')||self::read($w.'/vc-next.json')!==$bytes)self::fail('Unknown or altered VC commit pointer.');
            self::publish($w.'/vc-completed.json',['transaction'=>$id,'boot_id'=>$boot,'runtime_versions'=>$measured,'pointer_sha256'=>self::hash($bytes)]);
            if(!rename($r.'/control/runtime-pending.json',$w.'/outcome.json'))self::fail('Cannot retain completed VC transaction.');
            return ['state'=>'committed','transaction'=>$id,'version'=>$measured['vc'],'required'=>$p['target'],'active'=>true,'shared_downgrade'=>false];
        });
    }
}
