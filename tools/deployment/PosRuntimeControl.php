<?php

declare(strict_types=1);

require_once __DIR__.'/PosRuntimePlan.php';

/**
 * Durable runtime pointer journal; native adapter owns services, ACLs, backup,
 * binary/data directories and health measurements. No service mutation here.
 * A committed pointer is never automatically moved backwards.
 */
final class PosRuntimeControl
{
    private const NEXT=['prepared'=>'probe_verified','probe_verified'=>'maintenance_closed','maintenance_closed'=>'backup_verified','backup_verified'=>'switching','switching'=>'switched_locked','switched_locked'=>'committed','rollback_pending'=>'rolled_back_locked','rolled_back_locked'=>'aborted'];
    // A cold engine candidate is cloned only after the owned web gate and backup.
    private const NEXT_MARIA=['prepared'=>'maintenance_closed','maintenance_closed'=>'backup_verified','backup_verified'=>'probe_verified','probe_verified'=>'switching','switching'=>'switched_locked','switched_locked'=>'committed','rollback_pending'=>'rolled_back_locked','rolled_back_locked'=>'aborted'];
    private const TERMINAL=['committed','aborted'];
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function hash(string $raw):string{return hash('sha256',$raw);}
    private static function digest(mixed $v):bool{return is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/D',$v)===1;}
    private static function exact(array $a,array $keys):bool{$actual=array_keys($a);sort($actual,SORT_STRING);sort($keys,SORT_STRING);return $actual===$keys;}
    private static function root(string $path):string{
        if(is_link($path)||($r=realpath($path))===false||!is_dir($r.'/control')||is_link($r.'/control'))self::fail('Unsafe runtime transaction root.');
        return $r;
    }
    private static function read(string $path,int $max=1048576):string{return PosUpdateTrust::read($path,$max);}
    private static function object(string $path):array{return PosUpdateTrust::decodeCanonical(self::read($path));}
    private static function write(string $path,string $raw):void{
        if(file_exists($path)||is_link($path))self::fail('Runtime journal refuses overwrite.');
        $f=fopen($path,'xb');if(!$f)self::fail('Cannot write runtime journal.');
        try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||(function_exists('fsync')&&!fsync($f)))self::fail('Runtime journal write not durable.');}finally{fclose($f);}
    }
    private static function locked(string $r,callable $f):array{
        $path=$r.'/control/.runtime-pointer.lock';if(is_link($path))self::fail('Unsafe runtime lock.');
        $lock=fopen($path,'c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))self::fail('Runtime transaction busy.');
        try{return $f();}finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private static function allow(array $pending,string $from,string $to):bool{
        $next=isset($pending['components']['mariadb'])?self::NEXT_MARIA:self::NEXT;
        return !in_array($from,self::TERMINAL,true)&&(($next[$from]??null)===$to||($to==='rollback_pending'&&!in_array($from,['rollback_pending','rolled_back_locked'],true)));
    }
    private static function pending(string $r):array{return self::transactionRecord($r.'/control/runtime-pending.json');}
    private static function transactionRecord(string $path):array{
        $p=self::object($path);
        if(!self::exact($p,['format','transaction','schema','app_sha256','old_sha256','next_sha256','catalog_sha256','package_sha256','manifest_sha256','candidate_id','sequence','original_versions','target_versions','components'])||$p['format']!==1||!is_string($p['transaction'])||!preg_match('/\A[a-f0-9]{32}\z/D',$p['transaction'])||!is_int($p['schema'])||!is_int($p['sequence'])||$p['sequence']<2||!is_string($p['candidate_id'])||!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+-[a-f0-9]{40}\z/D',$p['candidate_id']))self::fail('Invalid runtime pending identity.');
        foreach(['app_sha256','old_sha256','next_sha256','catalog_sha256','package_sha256','manifest_sha256'] as $key)if(!self::digest($p[$key]))self::fail('Invalid runtime pending digest.');
        foreach(['original_versions','target_versions','components'] as $key)if(!is_array($p[$key])||!$p[$key])self::fail('Invalid runtime pending versions.');
        return $p;
    }
    private static function work(string $r,array $p):string{
        $w=$r.'/control/runtime-work-'.$p['transaction'];
        if(!is_dir($w)||is_link($w))self::fail('Missing runtime transaction directory.');
        foreach(['original.json'=>'old_sha256','next.json'=>'next_sha256','catalog.json'=>'catalog_sha256','package.json'=>'package_sha256'] as $file=>$digest)if(self::hash(self::read($w.'/'.$file,16*1024*1024))!==$p[$digest])self::fail('Runtime transaction material changed.');
        return $w;
    }
    private static function direction(string $r,array $p):string{
        $actual=self::hash(self::read($r.'/control/update-trust.json'));
        if($actual===$p['old_sha256'])return 'precommit';
        if($actual===$p['next_sha256'])return 'postcommit';
        self::fail('Unknown runtime compatibility pointer; manual review required.');
    }
    private static function events(string $w,array $p):array{
        $files=glob($w.'/??????.json')?:[];sort($files,SORT_STRING);
        if(!$files||count($files)>32)self::fail('Missing runtime journal events.');
        $last=null;$previous=null;$all=[];
        foreach($files as $i=>$file){
            if(basename($file)!==sprintf('%06d.json',$i+1))self::fail('Runtime journal gap.');
            $raw=self::read($file);$e=PosUpdateTrust::decodeCanonical($raw);
            if(!self::exact($e,['event','transaction','state','previous_sha256','evidence_sha256'])||$e['event']!==$i+1||$e['transaction']!==$p['transaction']||$e['previous_sha256']!==$previous||!is_string($e['state']))self::fail('Invalid runtime journal chain.');
            if($i===0){if($e['state']!=='prepared'||$e['evidence_sha256']!==null)self::fail('Invalid runtime initial state.');}
            else{
                if(!self::allow($p,$last['state'],$e['state'])||!self::digest($e['evidence_sha256']))self::fail('Invalid runtime journal transition.');
                $proof=self::read($w.'/evidence-'.$e['state'].'.json');
                if(self::hash($proof)!==$e['evidence_sha256'])self::fail('Runtime transition evidence changed.');
                $all[$e['state']]=PosUpdateTrust::decodeCanonical($proof);
                if($e['state']==='switching'&&(!self::digest($all['switching']['native_plan_sha256']??null)||self::hash(self::read($w.'/native-swap.json'))!==$all['switching']['native_plan_sha256']))self::fail('Runtime native swap plan changed after journaled authorization.');
            }
            $previous=self::hash($raw);$last=$e;
        }
        return ['last'=>$last,'hash'=>$previous,'evidence'=>$all];
    }
    private static function append(string $w,array $p,?array $prev,string $state,?string $proof):void{
        $n=$prev===null?1:$prev['last']['event']+1;
        if($prev!==null&&!self::allow($p,$prev['last']['state'],$state))self::fail('Illegal runtime transition.');
        $raw=PosUpdateTrust::canonical(['event'=>$n,'transaction'=>$p['transaction'],'state'=>$state,'previous_sha256'=>$prev['hash']??null,'evidence_sha256'=>$proof===null?null:self::hash($proof)]);
        $temp=$w.'/.runtime-event-'.bin2hex(random_bytes(8));$target=$w.'/'.sprintf('%06d.json',$n);
        self::write($temp,$raw);
        if(file_exists($target)||!rename($temp,$target))self::fail('Cannot publish runtime journal event.');
    }
    private static function gate(string $r,?string $id=null):bool{
        $file=$r.'/config/apache/update-block.flag';
        if(is_link($file)||file_exists($file)&&!is_file($file))self::fail('Unsafe maintenance gate.');
        if(!is_file($file))return false;
        if($id!==null){$gate=json_decode(self::read($file,65536),true,16,JSON_THROW_ON_ERROR);if(($gate['transaction']??null)!==$id)self::fail('Maintenance gate belongs to another transaction.');}
        return true;
    }
    private static function ensureApp(string $r,array $p):void{
        if(self::hash(self::read($r.'/control/installed.json'))!==$p['app_sha256'])self::fail('Application generation changed during runtime transaction.');
    }
    /** Must run under the fixed native manager command lock. */
    public static function begin(string $installation,string $delivery,int $schema,array $measured,int $now):array{
        $r=self::root($installation);
        return self::locked($r,static function()use($r,$delivery,$schema,$measured,$now):array{
            foreach(['runtime-pending.json','manager-pending.json','FAILED.json'] as $f)if(file_exists($r.'/control/'.$f)||is_link($r.'/control/'.$f))self::fail('Unfinished maintenance requires recovery.');
            if(self::gate($r))self::fail('An existing maintenance gate must be recovered first.');
            foreach(glob($r.'/control/*',GLOB_ONLYDIR)?:[] as $dir){
                if(!preg_match('/\A[a-f0-9]{32}\z/D',basename($dir)))continue;
                if(is_link($dir))self::fail('Unsafe application journal.');
                $events=glob($dir.'/??????.json')?:[];sort($events,SORT_STRING);if(!$events)self::fail('Application journal incomplete.');
                $last=json_decode(self::read(end($events)),true,16,JSON_THROW_ON_ERROR);
                if(!in_array($last['state']??null,self::TERMINAL,true))self::fail('Application update is pending.');
            }
            $stage=PosRuntimePlan::prepare($r,$delivery,$schema,$measured,$now)['candidate'];
            if(isset($stage['components']['vc']))self::fail('Shared VC prerequisites require the dedicated restart-aware activation path.');
            $b=PosApplicationPackage::bundle($delivery);
            $old=self::read($r.'/control/update-trust.json');$d=PosUpdateTrust::decodeCanonical($old);
            $target=$d['runtime_versions'];$next=$d;
            foreach($stage['components'] as $k=>$v){
                $target[$k]=$v['to'];
                $next['runtime_component_proofs'][$k]=['release_id'=>$stage['id'],'version'=>$v['to'],'manifest_sha256'=>$stage['manifest_sha256'],'package_sha256'=>$stage['package_sha256']];
            }
            $next['runtime_versions']=$target;$next['runtime_sequence']=$stage['sequence'];$nextRaw=PosUpdateTrust::canonical($next);
            $id=bin2hex(random_bytes(16));$w=$r.'/control/runtime-work-'.$id;
            if(!mkdir($w,0700))self::fail('Cannot create runtime transaction work.');
            foreach(['original.json'=>$old,'next.json'=>$nextRaw,'catalog.json'=>$b['catalog'],'package.json'=>$b['package']] as $name=>$raw)self::write($w.'/'.$name,$raw);
            $p=['format'=>1,'transaction'=>$id,'schema'=>$schema,'app_sha256'=>self::hash(self::read($r.'/control/installed.json')),'old_sha256'=>self::hash($old),'next_sha256'=>self::hash($nextRaw),'catalog_sha256'=>self::hash($b['catalog']),'package_sha256'=>$stage['package_sha256'],'manifest_sha256'=>$stage['manifest_sha256'],'candidate_id'=>$stage['id'],'sequence'=>$stage['sequence'],'original_versions'=>$measured,'target_versions'=>$target,'components'=>$stage['components']];
            self::append($w,$p,null,'prepared',null);
            $tmp=$r.'/control/.runtime-pending-'.$id;self::write($tmp,PosUpdateTrust::canonical($p));
            if(file_exists($r.'/control/runtime-pending.json')||!rename($tmp,$r.'/control/runtime-pending.json'))self::fail('Cannot publish runtime transaction.');
            return ['transaction'=>$id,'state'=>'prepared','candidate'=>$stage,'original_versions'=>$measured,'target_versions'=>$target,'active'=>false];
        });
    }
    private static function same(mixed $a,mixed $b):bool{return is_array($a)&&is_array($b)&&PosUpdateTrust::canonical($a)===PosUpdateTrust::canonical($b);}
    private static function evidence(string $r,array $p,array $j,string $state,array $e):void{
        if(($e['transaction']??null)!==$p['transaction'])self::fail('Runtime evidence belongs to a different transaction.');
        $maria=isset($p['components']['mariadb']);
        $backup=$j['evidence']['backup_verified']??null;
        switch($state){
            case 'probe_verified':
                if(($e['manifest_sha256']??null)!==$p['manifest_sha256']||!self::same($e['runtime_versions']??null,$p['target_versions'])||($e['isolated']??null)!==true||($e['http_ready']??null)!==true)self::fail('Isolated target runtime proof missing.');
                if($maria&&(!self::gate($r,$p['transaction'])||!is_array($backup)||($e['candidate_clean_shutdown']??null)!==true||($e['database_isolated']??null)!==true||($e['financial_digest']??null)!==$backup['financial_digest']||($e['schema_digest']??null)!==$backup['schema_digest']||($e['privileges_digest']??null)!==$backup['privileges_digest']))self::fail('Isolated upgraded MariaDB data/schema/privilege proof missing.');
                break;
            case 'maintenance_closed':
                if(($e['open_shifts']??null)!==0||($e['web_stopped']??null)!==true||!self::gate($r,$p['transaction']))self::fail('Maintenance barrier or closed shift proof missing.');
                break;
            case 'backup_verified':
                if(($e['verified']??null)!==true||!self::digest($e['backup_sha256']??null)||!self::digest($e['financial_digest']??null)||!self::gate($r,$p['transaction']))self::fail('Verified runtime backup proof missing.');
                if($maria&&(!self::digest($e['schema_digest']??null)||!self::digest($e['privileges_digest']??null)))self::fail('MariaDB backup requires logical schema and privilege fingerprints.');
                break;
            case 'switching':
                if(($e['rollback_material_ready']??null)!==true||($e['candidate_rechecked']??null)!==true||!self::gate($r,$p['transaction'])||!self::digest($e['native_plan_sha256']??null)||self::hash(self::read($r.'/control/runtime-work-'.$p['transaction'].'/native-swap.json'))!==$e['native_plan_sha256'])self::fail('Runtime rollback material missing or altered.');
                break;
            case 'switched_locked':
                if(!self::same($e['runtime_versions']??null,$p['target_versions'])||($e['schema']??null)!==$p['schema']||($e['http_ready']??null)!==true||($e['services_ready']??null)!==true||($e['service_identity_preserved']??null)!==true||($e['financial_digest']??null)!==($j['evidence']['backup_verified']['financial_digest']??null)||!self::gate($r,$p['transaction']))self::fail('New runtime health/financial reconciliation proof missing.');
                if($maria&&(($e['schema_digest']??null)!==$backup['schema_digest']||($e['privileges_digest']??null)!==$backup['privileges_digest']))self::fail('Switched MariaDB schema or privileges differ.');
                break;
            case 'rollback_pending':
                if(!in_array($e['reason']??null,['failure','interrupted','operator_abort'],true))self::fail('Runtime rollback reason invalid.');
                break;
            case 'rolled_back_locked':
                if(!self::same($e['runtime_versions']??null,$p['original_versions'])||($e['schema']??null)!==$p['schema']||($e['services_ready']??null)!==true||($e['http_ready']??null)!==true||isset($j['evidence']['backup_verified'])&&($e['financial_digest']??null)!==$j['evidence']['backup_verified']['financial_digest']||isset($j['evidence']['maintenance_closed'])&&!self::gate($r,$p['transaction']))self::fail('Original runtime/financial rollback proof missing.');
                if($maria&&is_array($backup)&&(($e['schema_digest']??null)!==$backup['schema_digest']||($e['privileges_digest']??null)!==$backup['privileges_digest']))self::fail('Rolled-back MariaDB schema or privileges differ.');
                break;
            default:self::fail('Native transition not allowed.');
        }
    }
    public static function advance(string $installation,string $id,string $state,array $evidence):array{
        $r=self::root($installation);
        return self::locked($r,static function()use($r,$id,$state,$evidence):array{
            $p=self::pending($r);if($p['transaction']!==$id||self::direction($r,$p)!=='precommit')self::fail('Cannot change committed or different runtime transaction.');
            self::ensureApp($r,$p);$w=self::work($r,$p);$j=self::events($w,$p);
            if(!self::allow($p,$j['last']['state'],$state)||in_array($state,self::TERMINAL,true))self::fail('Illegal native runtime phase.');
            self::evidence($r,$p,$j,$state,$evidence);
            $raw=PosUpdateTrust::canonical($evidence);
            $file=$w.'/evidence-'.$state.'.json';if(file_exists($file)){if(self::read($file)!==$raw)self::fail('Interrupted runtime evidence differs.');}else self::write($file,$raw);self::append($w,$p,$j,$state,$raw);
            return ['transaction'=>$id,'state'=>$state,'active'=>false];
        });
    }
    public static function status(string $installation):array{
        $r=self::root($installation);
        return self::locked($r,static function()use($r):array{
            $p=self::pending($r);$w=self::work($r,$p);$j=self::events($w,$p);$direction=self::direction($r,$p);
            if($j['last']['state']==='committed'&&$direction!=='postcommit'||$j['last']['state']==='aborted'&&$direction!=='precommit')self::fail('Runtime pointer/journal terminal state disagreement.');
            return ['transaction'=>$p['transaction'],'state'=>$j['last']['state'],'direction'=>$direction,'candidate_id'=>$p['candidate_id'],'components'=>$p['components'],'original_versions'=>$p['original_versions'],'target_versions'=>$p['target_versions'],'schema'=>$p['schema'],'gate_closed'=>self::gate($r,$p['transaction'])];
        });
    }
    public static function commit(string $installation,string $id,int $schema,array $measured,int $now):array{
        $r=self::root($installation);
        return self::locked($r,static function()use($r,$id,$schema,$measured,$now):array{
            $p=self::pending($r);if($p['transaction']!==$id||$schema!==$p['schema']||!self::same($measured,$p['target_versions']))self::fail('Measured target runtime/schema differs before commit.');
            self::ensureApp($r,$p);$w=self::work($r,$p);$j=self::events($w,$p);
            $direction=self::direction($r,$p);
            if($direction==='postcommit'&&$j['last']['state']==='committed')return ['transaction'=>$id,'state'=>'committed','active'=>true];
            if($j['last']['state']!=='switched_locked'||!self::gate($r,$p['transaction']))self::fail('Runtime switch/health and maintenance gate required.');
            if($direction==='precommit'){
                $checked=PosRuntimePlan::recheck($r,$w.'/catalog.json',$w.'/package.json',$schema,$p['original_versions'],$now)['candidate'];
                if($checked['id']!==$p['candidate_id']||$checked['manifest_sha256']!==$p['manifest_sha256']||$checked['package_sha256']!==$p['package_sha256'])self::fail('Runtime candidate changed before commit.');
                $temp=$r.'/control/.runtime-pointer-'.$id;
                $nextRaw=self::read($w.'/next.json');if(file_exists($temp)){if(self::read($temp)!==$nextRaw)self::fail('Interrupted runtime pointer material changed.');}else self::write($temp,$nextRaw);
                if(!rename($temp,$r.'/control/update-trust.json'))self::fail('Runtime pointer atomic switch failed.');
            }
            // A crash after the descriptor switch must recover forward, never
            // overwrite the newly committed runtime or restore old business data.
            $proof=PosUpdateTrust::canonical(['transaction'=>$id,'pointer_sha256'=>$p['next_sha256'],'runtime_versions'=>$measured]);
            $file=$w.'/evidence-committed.json';
            if(file_exists($file)){if(self::read($file)!==$proof)self::fail('Runtime commit proof changed.');}else self::write($file,$proof);
            self::append($w,$p,$j,'committed',$proof);
            return ['transaction'=>$id,'state'=>'committed','active'=>true];
        });
    }
    public static function abort(string $installation,string $id):array{
        $r=self::root($installation);
        return self::locked($r,static function()use($r,$id):array{
            $p=self::pending($r);if($p['transaction']!==$id||self::direction($r,$p)!=='precommit')self::fail('Committed runtime must recover forward.');
            self::ensureApp($r,$p);$w=self::work($r,$p);$j=self::events($w,$p);
            if($j['last']['state']==='aborted')return ['transaction'=>$id,'state'=>'aborted','active'=>false];
            if($j['last']['state']!=='rolled_back_locked')self::fail('Runtime rollback health proof required.');
            $proof=PosUpdateTrust::canonical(['transaction'=>$id,'pointer_sha256'=>$p['old_sha256']]);$file=$w.'/evidence-aborted.json';if(file_exists($file)){if(self::read($file)!==$proof)self::fail('Runtime abort proof changed.');}else self::write($file,$proof);self::append($w,$p,$j,'aborted',$proof);
            return ['transaction'=>$id,'state'=>'aborted','active'=>false];
        });
    }
    /**
     * Retention inventory is read-only. It deliberately excludes abandoned and
     * failed transactions, the latest successful generation for each component,
     * all installation/service paths and every backup. The native adapter must
     * reverify the exact encrypted backup before an explicitly confirmed purge.
     */
    public static function retentionInventory(string $installation,int $now,int $days=30):array{
        if($days<30||$days>365||$now<=0)self::fail('Runtime retention must be between 30 and 365 days.');
        $r=self::root($installation);
        return self::locked($r,static function()use($r,$now,$days):array{
            foreach(['runtime-pending.json','manager-pending.json','lan-pending.json','update-lan-continuation.json','backup-pending.json','FAILED.json'] as $name){
                if(file_exists($r.'/control/'.$name)||is_link($r.'/control/'.$name))self::fail('Finish pending maintenance before reviewing runtime retention.');
            }
            if(self::gate($r))self::fail('Finish pending maintenance before reviewing runtime retention.');
            $descriptor=self::object($r.'/control/update-trust.json');
            $installedSequence=$descriptor['runtime_sequence']??null;
            if(!is_int($installedSequence)||$installedSequence<1)self::fail('Runtime retention requires a measured installed descriptor.');
            $records=[];$latest=[];$latestProof=[];$seen=[];
            foreach(glob($r.'/control/runtime-work-*',GLOB_ONLYDIR)?:[] as $dir){
                if(!preg_match('/\Aruntime-work-([a-f0-9]{32})\z/D',basename($dir),$m)||is_link($dir))self::fail('Unsafe runtime transaction history.');
                $out=$dir.'/outcome.json';
                if(!is_file($out)||is_link($out))self::fail('Incomplete runtime transaction history.');
                $raw=self::object($out);
                // Shared VC prerequisite does not retain private binary/data
                // generations. Never include it in the deletion inventory.
                if(($raw['kind']??null)==='vc'){
                    $vc=self::object($dir.'/vc-completed.json');
                    if(($raw['transaction']??null)!==$m[1]||($vc['transaction']??null)!==$m[1]||!self::digest($vc['pointer_sha256']??null)||!is_int($raw['sequence']??null)||$raw['sequence']>$installedSequence||isset($seen[$raw['sequence']]))self::fail('Invalid completed VC prerequisite history.');
                    $seen[$raw['sequence']]=true;continue;
                }
                $p=self::transactionRecord($out);
                if($p['transaction']!==$m[1])self::fail('Runtime history identity differs.');
                $w=self::work($r,$p);$j=self::events($w,$p);
                $state=$j['last']['state'];
                if(!in_array($state,self::TERMINAL,true))self::fail('Runtime retention requires terminal history.');
                $trafficPath=$w.'/traffic-ready.json';$traffic=self::object($trafficPath);
                if(($traffic['transaction']??null)!==$p['transaction']||($traffic['traffic_ready']??null)!==true||($traffic['http_ready']??null)!==true||($traffic['services_ready']??null)!==true||($traffic['schema']??null)!==$p['schema']||!self::same($traffic['runtime_versions']??null,$state==='committed'?$p['target_versions']:$p['original_versions']))self::fail('Runtime history reopening evidence differs.');
                if($state!=='committed')continue;
                $seq=$p['sequence'];
                if($seq>$installedSequence||isset($seen[$seq]))self::fail('Runtime history sequence conflicts with installed generation.');
                $seen[$seq]=true;
                $components=array_keys($p['components']);sort($components,SORT_STRING);
                if(!$components||array_diff($components,['apache','php','mariadb']))self::fail('Unexpected retained runtime component.');
                $plan=json_decode(self::read($w.'/native-swap.json'),true,16,JSON_THROW_ON_ERROR);
                if(($plan['transaction']??null)!==$p['transaction']||($plan['manifest_sha256']??null)!==$p['manifest_sha256'])self::fail('Native retention material differs.');
                $backup=$j['evidence']['backup_verified']['backup_sha256']??null;
                if(!self::digest($backup))self::fail('Missing verified pre-update backup digest.');
                $stamp=filemtime($trafficPath);
                if($stamp===false||$stamp>$now)self::fail('Invalid runtime completion timestamp.');
                $assets=[];
                foreach($components as $component){
                    if($seq>($latest[$component]??0)){$latest[$component]=$seq;$latestProof[$component]=['release_id'=>$p['candidate_id'],'manifest_sha256'=>$p['manifest_sha256'],'package_sha256'=>$p['package_sha256'],'version'=>$p['target_versions'][$component]];}
                    $hash=$component==='mariadb'?($plan['slots']['binary']['old']??null):($plan['slots'][$component]['old']??null);
                    if(!self::digest($hash))self::fail('Missing retained binary digest.');
                    $assets[]=['relative'=>'native-retained/'.$component,'sha256'=>$hash,'kind'=>$component==='mariadb'?'maria':'web'];
                    if($component==='mariadb'){
                        $hash=$plan['slots']['data']['old']??null;if(!self::digest($hash))self::fail('Missing retained data digest.');
                        $assets[]=['relative'=>'native-retained-data/mariadb','sha256'=>$hash,'kind'=>'maria'];
                    }
                }
                if(!in_array('mariadb',$components,true)){
                    $hash=$plan['recovery_php_sha256']??null;if(!self::digest($hash))self::fail('Missing independent old PHP digest.');
                    $assets[]=['relative'=>'recovery-php','sha256'=>$hash,'kind'=>'web'];
                }
                $records[]=['transaction'=>$p['transaction'],'sequence'=>$seq,'components'=>$components,'completed_utc'=>gmdate('c',$stamp),'age_days'=>intdiv($now-$stamp,86400),'backup_sha256'=>$backup,'assets'=>$assets];
            }
            foreach(['apache','php','mariadb'] as $component){
                $proof=$descriptor['runtime_component_proofs'][$component]??null;
                if($proof===null&&!isset($latestProof[$component]))continue;
                if(!is_array($proof)||!isset($latestProof[$component]))self::fail('Missing current component history.');
                foreach($latestProof[$component] as $k=>$v)if(($proof[$k]??null)!==$v)self::fail('Current component differs from retained history.');
            }
            // A dual-component transition is indivisible for cleanup: if any
            // member is still the newest recovery generation, keep all of it.
            foreach($records as &$record){
                $protected=false;foreach($record['components'] as $c)if($latest[$c]===$record['sequence'])$protected=true;
                $record['eligible']=!$protected&&$record['age_days']>=$days;
                $record['reason']=$protected?'latest_component_generation':($record['age_days']<$days?'retention_period':'requires_verified_backup_and_confirmation');
            }unset($record);
            usort($records,static fn(array $a,array $b):int=>$a['sequence']<=>$b['sequence']);
            return ['retention_days'=>$days,'installed_runtime_sequence'=>$installedSequence,'records'=>$records,'active_changed'=>false];
        });
    }

    /** Release pending marker only after native confirms reopened healthy traffic. */
    public static function finish(string $installation,string $id,array $evidence):array{
        $r=self::root($installation);
        return self::locked($r,static function()use($r,$id,$evidence):array{
            $p=self::pending($r);if($p['transaction']!==$id||($evidence['transaction']??null)!==$id||($evidence['traffic_ready']??null)!==true||self::gate($r))self::fail('Runtime traffic reopening proof missing.');
            $w=self::work($r,$p);$j=self::events($w,$p);$state=$j['last']['state'];$direction=self::direction($r,$p);
            if(!in_array($state,self::TERMINAL,true)||($state==='committed')!==($direction==='postcommit'))self::fail('Runtime transaction not terminal.');
            if(!self::same($evidence['runtime_versions']??null,$direction==='postcommit'?$p['target_versions']:$p['original_versions'])||($evidence['schema']??null)!==$p['schema']||($evidence['services_ready']??null)!==true||($evidence['http_ready']??null)!==true)self::fail('Final measured runtime and traffic health differ.');
            $raw=PosUpdateTrust::canonical($evidence);$proof=$w.'/traffic-ready.json';
            if(file_exists($proof)){if(self::read($proof)!==$raw)self::fail('Runtime traffic proof changed.');}else self::write($proof,$raw);
            if(file_exists($w.'/outcome.json')||!rename($r.'/control/runtime-pending.json',$w.'/outcome.json'))self::fail('Cannot retain runtime transaction outcome.');
            return ['transaction'=>$id,'state'=>$state,'traffic_ready'=>true];
        });
    }
}
