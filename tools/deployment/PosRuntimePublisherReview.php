<?php

declare(strict_types=1);
require_once __DIR__.'/PosPublisherReview.php';
require_once __DIR__.'/PosRuntimePackage.php';

/**
 * Publisher workstation only. Separate independent CI verifier, owner review
 * and package signing. The runtime component artifact must be the identical
 * accepted bytes, never a replacement unsigned archive or a lab key.
 */
final class PosRuntimePublisherReview
{
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function hash(string $file):string{
        if(is_link($file)||!is_file($file)||filesize($file)<1||filesize($file)>1073741824)self::fail('Missing or unsafe runtime review file.');
        return hash_file('sha256',$file)?:self::fail('Cannot hash runtime review material.');
    }
    private static function hex(mixed $s,int $n=64):bool{return is_string($s)&&strlen($s)===$n&&ctype_xdigit($s)&&strtolower($s)===$s;}
    private static function exact(array $a,array $keys):bool{$x=array_keys($a);sort($x,SORT_STRING);sort($keys,SORT_STRING);return $x===$keys;}
    private static function verifyArtifact(string $zipPath,string $folder,array $ci):array{
        if(!is_dir($folder)||is_link($folder))self::fail('Invalid publisher runtime artifact folder.');
        $files=['manifest.json','release.zip','runtime-acceptance.json'];$names=array_values(array_diff(scandir($folder)?:[],['.','..']));sort($names,SORT_STRING);
        if($names!==$files||filesize($zipPath)!==$ci['artifact']['bytes']||self::hash($zipPath)!==$ci['artifact']['sha256'])self::fail('Runtime CI artifact identity/inventory differs.');
        $zip=new ZipArchive();if($zip->open($zipPath,ZipArchive::RDONLY)!==true)self::fail('Cannot read exact runtime CI artifact.');
        try{
            if($zip->numFiles!==count($files))self::fail('Unexpected CI runtime artifact entries.');
            $seen=[];$total=0;
            for($i=0;$i<$zip->numFiles;$i++){
                $st=$zip->statIndex($i);$n=$st['name']??null;
                if(!in_array($n,$files,true)||isset($seen[$n])||!is_int($st['size']??null)||$st['size']<1||($total+=$st['size'])>1073741824)self::fail('Unsafe runtime artifact entry.');
                $opsys=0;$attr=0;if(!$zip->getExternalAttributesIndex($i,$opsys,$attr)||($opsys===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0&&(($attr>>16)&0170000)!==0100000))self::fail('Runtime artifact entry is nonregular.');
                $in=$zip->getStream($n);if(!$in)self::fail('Cannot stream runtime artifact entry.');$h=hash_init('sha256');$count=0;
                try{while(!feof($in)){$s=fread($in,65536);if($s===false||($count+=strlen($s))>$st['size'])self::fail('Runtime artifact entry size differs.');hash_update($h,$s);}}finally{fclose($in);}
                if($count!==$st['size']||filesize($folder.'/'.$n)!==$count||hash_final($h)!==self::hash($folder.'/'.$n))self::fail('Publisher runtime folder differs from tested artifact.');
                $seen[$n]=true;
            }
        }finally{$zip->close();}
        $m=PosRuntimePackage::inspect($folder.'/release.zip',$folder.'/manifest.json');
        if($m['commit']!==$ci['commit']||$ci['artifact']['name']!=='pos-runtime-review-candidate-'.$ci['commit'].'-'.implode('-',array_keys($m['components'])))self::fail('Runtime package source or component differs from exact tested artifact.');
        $raw=PosUpdateTrust::read($folder.'/runtime-acceptance.json',1048576);
        $proof=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($proof)||!self::exact($proof,['format','commit','manifest_sha256','archive_sha256','native_run_id','components'])||$proof['format']!==1||$proof['commit']!==$ci['commit']||$proof['native_run_id']!==$ci['native_run_id']||$proof['manifest_sha256']!==self::hash($folder.'/manifest.json')||$proof['archive_sha256']!==$m['archive_sha256']||!is_array($proof['components'])||array_keys($proof['components'])!==array_keys($m['components']))self::fail('Native acceptance not bound to exact selected component package.');
        foreach($m['components'] as $kind=>$c){
            $p=$proof['components'][$kind];
            if(!is_array($p)||!self::exact($p,['from','to','actual_vendor','health','rollback','finance','restart_policy','already_compatible'])||$p['from']!==$c['from']||$p['to']!==$c['to']||$p['actual_vendor']!==true||$p['health']!==true)self::fail('Runtime component native evidence incomplete.');
            if($kind==='vc'){
                if($p['restart_policy']!==true||$p['already_compatible']!==true||$p['rollback']!==false||$p['finance']!==true)self::fail('Shared prerequisite restart/skip/no-downgrade evidence required.');
            }elseif($p['rollback']!==true||$p['finance']!==true||$p['restart_policy']!==false||$p['already_compatible']!==false)self::fail('Actual engine upgrade, failure recovery and finance evidence required.');
        }
        return $m;
    }
    private static function evidence(array $ci,int $now):void{
        if(!self::exact($ci,['format','kind','repository','branch','commit','verified_at','native_run_id','native_job_id','native_conclusion','foundation_run_id','foundation_conclusion','artifact'])||$ci['format']!==1||$ci['kind']!=='pos-runtime-ci-evidence'||$ci['repository']!=='e-proo/pos'||$ci['branch']!=='pos/development'||!self::hex($ci['commit'],40)||!is_int($ci['verified_at'])||$ci['verified_at']>$now+60||$ci['verified_at']<$now-172800||$ci['native_conclusion']!=='success'||$ci['foundation_conclusion']!=='success')self::fail('Exact native runtime CI was not independently accepted.');
        foreach(['native_run_id','native_job_id','foundation_run_id'] as $k)if(!is_int($ci[$k])||$ci[$k]<1)self::fail('Invalid native acceptance reference.');
        $a=$ci['artifact'];if(!is_array($a)||!self::exact($a,['id','run_id','name','bytes','sha256','expires_at'])||$a['run_id']!==$ci['native_run_id']||(!is_string($a['name'])||!preg_match('/\Apos-runtime-review-candidate-'.preg_quote($ci['commit'],'/').'-(?:apache|php|mariadb|vc|apache-php)\z/D',$a['name']))||!is_int($a['id'])||$a['id']<1||!is_int($a['bytes'])||$a['bytes']<1||$a['bytes']>1073741824||!self::hex($a['sha256'])||!is_int($a['expires_at'])||$a['expires_at']<=$now)self::fail('Exact runtime CI artifact reference incomplete.');
    }
    public static function authorize(string $ciRaw,string $decisionRaw,?string $betaRaw,string $reviewPem,string $reviewPin,string $ownerPem,string $ownerPin,string $zip,string $folder,int $now):array{
        if($reviewPin===$ownerPin)self::fail('Runtime CI reviewer and owner must be independent.');
        $ci=PosPublisherReview::verify($ciRaw,$reviewPem,$reviewPin,'pos-runtime-ci-evidence');self::evidence($ci,$now);
        $d=PosPublisherReview::verify($decisionRaw,$ownerPem,$ownerPin,'pos-runtime-owner-decision');
        if(!self::exact($d,['format','kind','ci_sha256','source_commit','release_id','archive_sha256','manifest_sha256','acceptance_sha256','domain','root_version','issued_at','expires_at','visibility','notes','compatibility','rollout','beta_acceptance_sha256'])||$d['format']!==1||$d['ci_sha256']!==self::sha($ciRaw)||$d['source_commit']!==$ci['commit']||!in_array($d['domain'],['beta','stable'],true)||!in_array($d['visibility'],['private','public'],true)||!is_int($d['root_version'])||$d['root_version']<1||!is_int($d['issued_at'])||!is_int($d['expires_at'])||$d['issued_at']>$now+60||$d['expires_at']<=$now||$d['expires_at']-$d['issued_at']>30*86400||!is_string($d['notes'])||trim($d['notes'])===''||strlen($d['notes'])>8192)self::fail('Invalid exact owner runtime decision.');
        $m=self::verifyArtifact($zip,$folder,$ci);
        if($d['release_id']!==$m['id']||$d['archive_sha256']!==$m['archive_sha256']||$d['manifest_sha256']!==self::hash($folder.'/manifest.json')||$d['acceptance_sha256']!==self::hash($folder.'/runtime-acceptance.json'))self::fail('Owner decision does not bind native accepted runtime bytes.');
        $scope=$d['rollout'];
        if(!is_array($scope)||!self::exact($scope,['mode','customers'])||!in_array($scope['mode'],['pilot','all'],true)||!is_array($scope['customers'])||!array_is_list($scope['customers'])||count($scope['customers'])>100||($scope['mode']==='pilot'&&!$scope['customers'])||($scope['mode']==='all'&&$scope['customers']))self::fail('Invalid runtime rollout scope.');
        $unique=[];foreach($scope['customers'] as $id){if(!is_string($id)||!preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D',$id)||isset($unique[$id]))self::fail('Invalid runtime pilot identity.');$unique[$id]=true;}
        if($d['visibility']==='public'&&($d['domain']!=='stable'||$scope['mode']!=='all'))self::fail('Public runtime distribution requires Stable all scope.');
        $c=$d['compatibility'];if(!is_array($c)||!self::exact($c,['platform','architecture','manager_min','manager_max','runtime_min','runtime_max','schema_from_min','schema_from_max','schema_to','migration','from_sequence_min','from_sequence_max'])||$c['platform']!=='windows'||$c['architecture']!=='x64'||$c['migration']!=='none'||$c['from_sequence_min']!==$m['sequence']-1||$c['from_sequence_max']!==$m['sequence']-1||!is_int($c['schema_from_min'])||$c['schema_from_min']!==$c['schema_from_max']||$c['schema_from_min']!==$c['schema_to'])self::fail('Runtime compatibility must preserve app schema and use exact preceding sequence.');
        $range=static function(mixed $min,mixed $max):bool{
            foreach([$min,$max] as $v)if(!is_string($v)||strlen($v)>40||!preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2,3}\z/D',$v))return false;
            return version_compare($min,$max,'<=');
        };
        if($c['schema_from_min']<0||!$range($c['manager_min'],$c['manager_max'])||!is_array($c['runtime_min'])||!is_array($c['runtime_max'])||!self::exact($c['runtime_min'],['apache','php','mariadb','vc'])||!self::exact($c['runtime_max'],['apache','php','mariadb','vc']))self::fail('Runtime manager or platform version ranges are malformed.');
        foreach(['apache','php','mariadb','vc'] as $kind)if(!$range($c['runtime_min'][$kind],$c['runtime_max'][$kind]))self::fail('Inverted runtime compatibility range.');
        foreach($m['components'] as $name=>$component)if(($c['runtime_min'][$name]??null)!==$component['from']||($c['runtime_max'][$name]??null)!==$component['from'])self::fail('Selected runtime version base is not exact.');
        if($d['domain']==='beta'){if($betaRaw!==null||$d['beta_acceptance_sha256']!==null)self::fail('Unexpected Beta proof.');}
        else{
            if($betaRaw===null||$d['beta_acceptance_sha256']!==self::sha($betaRaw))self::fail('Stable runtime requires exact signed Beta acceptance.');
            $b=PosPublisherReview::verify($betaRaw,$ownerPem,$ownerPin,'pos-runtime-beta-acceptance');
            if(!self::exact($b,['format','kind','release_id','archive_sha256','manifest_sha256','artifact_sha256','ci_sha256','accepted_at','result_sha256'])||$b['format']!==1||$b['release_id']!==$m['id']||$b['archive_sha256']!==$m['archive_sha256']||$b['manifest_sha256']!==$d['manifest_sha256']||$b['artifact_sha256']!==$ci['artifact']['sha256']||$b['ci_sha256']!==self::sha($ciRaw)||!is_int($b['accepted_at'])||$b['accepted_at']>$d['issued_at']||$b['accepted_at']>$now||!self::hex($b['result_sha256']))self::fail('Stable must use exactly the accepted Beta runtime bytes.');
        }
        $package=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>$d['domain'],'root_version'=>$d['root_version'],'issued_at'=>$d['issued_at'],'expires_at'=>$d['expires_at'],'release_id'=>$m['id'],'version'=>$m['version'],'sequence'=>$m['sequence'],'source_commit'=>$m['commit'],'package_type'=>'runtime','visibility'=>$d['visibility'],'approval_sha256'=>self::sha($decisionRaw),'notes'=>$d['notes'],'archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>$d['manifest_sha256'],'compatibility'=>$c];
        return ['package'=>$package,'rollout'=>$scope,'components'=>$m['components'],'ci_sha256'=>self::sha($ciRaw),'decision_sha256'=>self::sha($decisionRaw)];
    }
    private static function sha(string $raw):string{return hash('sha256',$raw);}
    public static function publication(array $review,string $root,string $pin,string $catalog,string $package,string $folder,int $now,int $catalogCount=1):array{
        $expected=$review['package'];$domain=$expected['domain'];$c=$expected['compatibility'];
        $state=PosUpdateTrust::bootstrap($root,$pin,$domain,$now);
        $accepted=PosUpdateTrust::acceptCatalog($root,$catalog,$state,$now);
        if($catalogCount<1||$catalogCount>16||count($accepted['catalog']['packages'])!==$catalogCount)self::fail('Exact independently reviewed runtime catalog inventory required.');
        $context=['domain'=>$domain,'platform'=>'windows','architecture'=>'x64','manager_version'=>$c['manager_min'],'runtime_versions'=>$c['runtime_min'],'schema_version'=>$c['schema_from_min'],'sequences'=>['application'=>0,'manager'=>0,'runtime'=>$c['from_sequence_min'],'installer'=>0]];
        $v=PosUpdateTrust::authorizePackage($root,$catalog,$package,$accepted['state'],$context,'runtime',$now);
        if(PosUpdateTrust::canonical($v['package'])!==PosUpdateTrust::canonical($expected))self::fail('Publisher runtime signature does not bind exact review.');
        $raw=PosUpdateTrust::read($folder.'/manifest.json',16*1024*1024);
        PosRuntimePackage::bound($raw,$v['package'],$context);PosRuntimePackage::inspect($folder.'/release.zip',$folder.'/manifest.json');
        return ['catalog'=>$accepted['catalog'],'package'=>$v['package'],'rollout'=>$review['rollout'],'decision_sha256'=>$review['decision_sha256'],'ci_sha256'=>$review['ci_sha256'],'catalog_sha256'=>self::sha($catalog),'envelope_sha256'=>self::sha($package)];
    }
    public static function expansion(array $review,string $extensionRaw,string $ownerPem,string $ownerPin,string $root,string $pin,string $priorCatalog,string $catalog,string $package,string $folder,int $now,int $catalogCount=1,int $priorCount=1):array{
        $v=PosPublisherReview::verify($extensionRaw,$ownerPem,$ownerPin,'pos-scope-expansion');
        $old=self::publication($review,$root,$pin,$priorCatalog,$package,$folder,$now,$priorCount);
        $next=self::publication($review,$root,$pin,$catalog,$package,$folder,$now,$catalogCount);
        if(!self::exact($v,['format','kind','package_release_id','original_decision_sha256','prior_catalog_sha256','new_catalog_sha256','package_envelope_sha256','scope','issued_at','expires_at'])
            ||$v['format']!==1||$review['rollout']['mode']!=='pilot'||$v['scope']!=='all'||$v['package_release_id']!==$old['package']['release_id']
            ||$v['original_decision_sha256']!==$review['decision_sha256']||$v['prior_catalog_sha256']!==$old['catalog_sha256']||$v['new_catalog_sha256']!==$next['catalog_sha256']
            ||$v['package_envelope_sha256']!==$old['envelope_sha256']||$next['catalog']['version']<=$old['catalog']['version']||!is_int($v['issued_at'])||!is_int($v['expires_at'])
            ||$v['issued_at']>$now+60||$v['expires_at']<=$now||$v['expires_at']-$v['issued_at']>86400||$next['catalog']['expires_at']>$v['expires_at'])self::fail('Invalid exact runtime scope expansion.');
        $next['rollout']=['mode'=>'all','customers'=>[]];$next['scope_expansion_sha256']=self::sha($extensionRaw);$next['prior_catalog_sha256']=$old['catalog_sha256'];return $next;
    }

}
