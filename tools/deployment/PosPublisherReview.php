<?php

declare(strict_types=1);

require_once __DIR__.'/PosApplicationPackage.php';

/**
 * Publisher-workstation review. Never loaded by POS or the maintenance
 * manager. Separate review/owner attestations; package signer is independent.
 * No private-key generation, upload, publication or customer action here.
 */
final class PosPublisherReview
{
    private const KINDS=['pos-ci-evidence','pos-owner-decision','pos-beta-acceptance','pos-scope-expansion','pos-runtime-ci-evidence','pos-runtime-owner-decision','pos-runtime-beta-acceptance','pos-manager-ci-evidence','pos-manager-owner-decision','pos-manager-beta-acceptance','pos-manager-base-ci','pos-manager-base-owner'];
    private const MAX=1073741824;
    private const FILES=['build-evidence.json','manifest.json','release.zip','sbom.cdx.json'];
    private static function fail(string $message):never{throw new RuntimeException($message);}
    private static function digest(string $file):string
    {
        if(!is_file($file)||is_link($file)||filesize($file)===false||filesize($file)<1||filesize($file)>self::MAX)self::fail('Invalid review file.');
        return hash_file('sha256',$file)?:self::fail('Cannot hash review file.');
    }
    private static function keys(array $value,array $expected):bool{$actual=array_keys($value);sort($actual,SORT_STRING);sort($expected,SORT_STRING);return $actual===$expected;}
    private static function hex(mixed $value,int $length=64):bool{return is_string($value)&&strlen($value)===$length&&ctype_xdigit($value)&&strtolower($value)===$value;}
    private static function prefix(string $kind):string
    {
        if(!in_array($kind,self::KINDS,true))self::fail('Unsupported publisher review kind.');
        return "POS-PUBLISHER-REVIEW-v1:".$kind."\n";
    }
    /** The caller must load the separate encrypted offline key, never CI credentials. */
    public static function sign(array $record,OpenSSLAsymmetricKey $key):string
    {
        $kind=$record['kind']??'';$prefix=self::prefix($kind);
        $pem=openssl_pkey_get_details($key)['key']??'';$id=PosUpdateTrust::publicKeyId($pem);
        $payload=PosUpdateTrust::canonical($record);
        if(!openssl_sign($prefix.$payload,$signature,$key,OPENSSL_ALGO_SHA256))self::fail('Review signing failed.');
        return PosUpdateTrust::canonical(['key_id'=>$id,'payload'=>base64_encode($payload),'signature'=>base64_encode($signature)]);
    }
    public static function verify(string $raw,string $publicPem,string $expectedId,string $kind):array
    {
        if(!self::hex($expectedId)||!hash_equals($expectedId,PosUpdateTrust::publicKeyId($publicPem)))self::fail('Review key differs from independent pin.');
        $e=PosUpdateTrust::decodeCanonical($raw);
        if(!self::keys($e,['key_id','payload','signature'])||$e['key_id']!==$expectedId||!is_string($e['payload'])||!is_string($e['signature']))self::fail('Invalid review envelope.');
        $payload=base64_decode($e['payload'],true);$sig=base64_decode($e['signature'],true);
        if($payload===false||$sig===false||base64_encode($payload)!==$e['payload']||base64_encode($sig)!==$e['signature']||!in_array(strlen($sig),[384,512],true))self::fail('Invalid review signature encoding.');
        $record=PosUpdateTrust::decodeCanonical($payload);
        if(($record['kind']??null)!==$kind||openssl_verify(self::prefix($kind).$payload,$sig,$publicPem,OPENSSL_ALGO_SHA256)!==1)self::fail('Review signature or role invalid.');
        return $record;
    }
    private static function policy():array
    {
        $php=['8.2','8.3','8.4','8.5'];$matrix=[];$style=[];$lint=['Rector'];
        foreach($php as $v){foreach(['mariadb:10.6','mariadb:10.11','mysql:8.0','mysql:8.4'] as $db)$matrix[]="PHP $v / $db Tests";$style[]="PHP $v Style (no new legacy debt)";$lint[]="PHP Lint $v";}
        return ['.github/workflows/phpunit.yml'=>$matrix,'.github/workflows/main.yml'=>$style,'.github/workflows/php-linter.yml'=>$lint,
            '.github/workflows/pos-windows-deployment.yml'=>['package-and-journal (windows-latest)','package-and-journal (ubuntu-24.04)'],
            '.github/workflows/pos-native-windows-integration.yml'=>['native-install'],'.github/workflows/pos-update-gateway.yml'=>['isolated-gateway'],
            '.github/workflows/build-release.yml'=>['Build','Validate Docker Image (no registry publication)']];
    }
    private static function evidence(array $ci,int $now):void
    {
        if(!self::keys($ci,['format','kind','repository','branch','commit','verified_at','artifact','checks'])||$ci['format']!==1||$ci['kind']!=='pos-ci-evidence'||$ci['repository']!=='e-proo/pos'||$ci['branch']!=='pos/development'||!self::hex($ci['commit'],40)||!is_int($ci['verified_at'])||$ci['verified_at']>$now+60||$ci['verified_at']<$now-172800)self::fail('CI evidence is stale or not exact approved branch.');
        $a=$ci['artifact'];$checks=$ci['checks'];$policy=self::policy();
        if(!is_array($a)||!self::keys($a,['id','run_id','name','sha256','bytes','expires_at'])||$a['name']!=='pos-unsigned-candidate-'.$ci['commit']||!self::hex($a['sha256'])||!is_int($a['bytes'])||$a['bytes']<1||$a['bytes']>self::MAX||!is_int($a['expires_at'])||$a['expires_at']<=$now||!is_int($a['id'])||$a['id']<1||!is_int($a['run_id'])||$a['run_id']<1||!is_array($checks)||!array_is_list($checks)||count($checks)!==count($policy))self::fail('Incomplete exact artifact/CI evidence.');
        $runIds=[];$mapped=[];
        foreach($checks as $c){if(!is_array($c)||!self::keys($c,['path','run_id','attempt','jobs'])||!is_string($c['path'])||!isset($policy[$c['path']])||isset($mapped[$c['path']]))self::fail('Unexpected or duplicate workflow.');$mapped[$c['path']]=$c;}
        foreach($policy as $path=>$expected){
            $c=$mapped[$path];if(!is_array($c)||!is_int($c['run_id'])||$c['run_id']<1||isset($runIds[$c['run_id']])||!is_int($c['attempt'])||$c['attempt']<1||!is_array($c['jobs'])||!array_is_list($c['jobs']))self::fail('Malformed CI run evidence.');
            $runIds[$c['run_id']]=true;$names=[];
            foreach($c['jobs'] as $job){
                if(!is_array($job)||!self::keys($job,['id','name','conclusion'])||!is_int($job['id'])||$job['id']<1||!is_string($job['name'])||isset($names[$job['name']]))self::fail('Duplicate or malformed CI job.');
                $names[$job['name']]=$job['conclusion'];
                if($path==='.github/workflows/build-release.yml'&&in_array($job['name'],['Prepare Legacy Preview Draft','Create Official Release (Draft)'],true)){
                    if($job['conclusion']!=='skipped')self::fail('Unexpected release publication path.');
                }elseif($job['conclusion']!=='success')self::fail('CI job did not pass.');
            }
            foreach($expected as $name)if(($names[$name]??null)!=='success')self::fail('Required CI job missing or not successful.');
        }
        if($a['run_id']!==$mapped['.github/workflows/build-release.yml']['run_id'])self::fail('Candidate artifact does not belong to accepted build.');
    }
    private static function privateEvidence(array $ci,int $now):array
    {
        require_once __DIR__.'/PosPrivateAppReview.php';
        if(!self::keys($ci,['format','kind','repository','branch','commit','verified_at','artifact','scoped'])||$ci['format']!==2||$ci['kind']!=='pos-ci-evidence'||$ci['repository']!=='e-proo/pos'||$ci['branch']!=='pos/development'||!self::hex($ci['commit'],40)||!is_int($ci['verified_at'])||$ci['verified_at']>$now+60||$ci['verified_at']<$now-172800)self::fail('Invalid scoped reviewer evidence.');
        // The operator must install this separately reviewed policy context in a
        // new protected versioned directory. It is deliberately absent from the
        // repository, old publisher, CI, candidate package and download worker.
        $policyFile=__DIR__.'/pos-private-app-reviewed-context.json';
        if(!is_file($policyFile)||is_link($policyFile))self::fail('No independently provisioned private scope policy context.');
        $p=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($policyFile,65536));
        if(!self::keys($p,['format','kind','base','candidate','harness_commit','harness_branch','approved_scope_sha256','approved_policy_commit'])||$p['format']!==1||$p['kind']!=='pos-private-app-reviewed-context'||!self::hex($p['approved_scope_sha256'])||$p['harness_branch']!=='pos/development'||$p['harness_commit']!==$ci['commit']||!self::hex($p['approved_policy_commit'],40))self::fail('Invalid reviewed private scope context.');
        $a=$ci['artifact'];$s=$ci['scoped'];
        if(!is_array($a)||!self::keys($a,['id','run_id','name','sha256','bytes','expires_at'])||$a['name']!=='pos-unsigned-candidate-'.$ci['commit']||!self::hex($a['sha256'])||!is_int($a['bytes'])||$a['bytes']<1||$a['bytes']>self::MAX||!is_int($a['expires_at'])||$a['expires_at']<=$now||!is_int($a['id'])||$a['id']<1||!is_int($a['run_id'])||$a['run_id']<1||!is_array($s)||($s['commit']??null)!==$ci['commit']||($s['scope_sha256']??null)!==$p['approved_scope_sha256'])self::fail('Incomplete scoped artifact evidence.');
        if(isset($s['scope']['policy_overlay'])&&($s['scope']['policy_overlay']['commit']??null)!==$p['approved_policy_commit'])self::fail('Policy overlay differs from separately approved tooling.');
        PosPrivateAppReview::evidence($s,$p['base'],$p['candidate'],$p['harness_commit'],$p['harness_branch'],$now);
        $b=$s['candidate']['artifact'];if($b['id']!==$a['id']||$b['run_id']!==$a['run_id']||$b['sha256']!==$a['sha256']||$b['bytes']!==$a['bytes'])self::fail('Scoped candidate build differs.');
        return $p;
    }
    private static function artifact(array $ci,string $zipPath,string $build):array
    {
        $a=$ci['artifact'];if(filesize($zipPath)!==$a['bytes']||!hash_equals($a['sha256'],self::digest($zipPath)))self::fail('Exact CI artifact ZIP digest mismatch.');
        if(!is_dir($build)||is_link($build))self::fail('Unsafe review build folder.');
        $names=array_values(array_diff(scandir($build)?:[],['.','..']));sort($names,SORT_STRING);if($names!==self::FILES)self::fail('Unexpected review build files.');
        $zip=new ZipArchive();if($zip->open($zipPath,ZipArchive::RDONLY)!==true)self::fail('Cannot inspect exact CI artifact.');
        $seen=[];$total=0;
        try{
            if($zip->numFiles!==count(self::FILES))self::fail('Unexpected artifact inventory.');
            for($i=0;$i<$zip->numFiles;$i++){
                $st=$zip->statIndex($i);$name=$st['name']??'';if(!in_array($name,self::FILES,true)||isset($seen[$name])||!is_int($st['size']??null)||$st['size']<1||($total+=$st['size'])>self::MAX)self::fail('Unsafe CI artifact entry.');
                $opsys=0;$attr=0;if(!$zip->getExternalAttributesIndex($i,$opsys,$attr)||($opsys===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0&&(($attr>>16)&0170000)!==0100000))self::fail('Nonregular CI artifact entry.');
                $f=$build.'/'.$name;$stream=$zip->getStream($name);if($stream===false)self::fail('Cannot read exact artifact entry.');
                $h=hash_init('sha256');$bytes=0;
                try{while(!feof($stream)){$chunk=fread($stream,65536);if($chunk===false||($bytes+=strlen($chunk))>$st['size'])self::fail('Artifact entry size mismatch.');hash_update($h,$chunk);}}
                finally{fclose($stream);}
                if($bytes!==$st['size']||filesize($f)!==$bytes||!hash_equals(self::digest($f),hash_final($h)))self::fail('Local build differs from exact CI artifact.');
                $seen[$name]=true;
            }
        }finally{$zip->close();}
        $m=PosRelease::inspectUnsignedApplication($build.'/release.zip',$build.'/manifest.json');
        if($m['commit']!==$ci['commit'])self::fail('Build is not exact tested commit.');
        return $m;
    }
    /** Return unsigned metadata only after two independent pinned attestations and exact CI bytes. */
    public static function authorize(string $ciRaw,string $decisionRaw,?string $betaRaw,string $reviewPem,string $reviewPin,string $ownerPem,string $ownerPin,string $zipPath,string $build,int $now):array
    {
        if($reviewPin===$ownerPin)self::fail('CI verifier and publisher owner must be distinct.');
        $ci=self::verify($ciRaw,$reviewPem,$reviewPin,'pos-ci-evidence');$scoped=null;if(($ci['format']??null)===2)$scoped=self::privateEvidence($ci,$now);else self::evidence($ci,$now);
        $decision=self::verify($decisionRaw,$ownerPem,$ownerPin,'pos-owner-decision');
        if(!self::keys($decision,['format','kind','ci_sha256','source_commit','archive_sha256','file_manifest_sha256','build_evidence_sha256','sbom_sha256','domain','root_version','issued_at','expires_at','visibility','notes','compatibility','rollout','beta_acceptance_sha256'])||$decision['format']!==1||$decision['ci_sha256']!==hash('sha256',$ciRaw)||$decision['source_commit']!==$ci['commit']||!in_array($decision['domain'],['beta','stable'],true)||!in_array($decision['visibility'],['private','public'],true)||!is_int($decision['issued_at'])||!is_int($decision['expires_at'])||$decision['issued_at']>$now+60||$decision['expires_at']<=$now||$decision['expires_at']-$decision['issued_at']>86400*30||!is_string($decision['notes'])||trim($decision['notes'])===''||strlen($decision['notes'])>8192)self::fail('Invalid owner decision or exact CI binding.');
        $rollout=$decision['rollout'];
        if(!is_array($rollout)||!self::keys($rollout,['mode','customers'])||!in_array($rollout['mode'],['pilot','all'],true)||!is_array($rollout['customers'])||!array_is_list($rollout['customers'])||count($rollout['customers'])>100||($rollout['mode']==='pilot'&&$rollout['customers']===[])||($rollout['mode']==='all'&&$rollout['customers']!==[]))self::fail('Invalid owner rollout.');
        $unique=[];foreach($rollout['customers'] as $id){if(!is_string($id)||!preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D',$id)||isset($unique[$id]))self::fail('Invalid pilot scope.');$unique[$id]=true;}
        if($decision['visibility']==='public'&&($decision['domain']!=='stable'||$rollout['mode']!=='all'))self::fail('Public distribution requires explicit Stable all-scope review.');
        if($scoped!==null)PosPrivateAppReview::privateDecision($decision,$scoped['base']['sequence'],$scoped['base']['schema'],$scoped['candidate']['schema']);
        $m=self::artifact($ci,$zipPath,$build);
        if($scoped!==null&&($m['sequence']!==$scoped['candidate']['sequence']||$m['archive_sha256']!==$scoped['candidate']['archive_sha256']||self::digest($build.'/manifest.json')!==$scoped['candidate']['manifest_sha256']))self::fail('Scoped file manifest or candidate archive differs.');
        foreach(['archive_sha256'=>$m['archive_sha256'],'file_manifest_sha256'=>self::digest($build.'/manifest.json'),'build_evidence_sha256'=>self::digest($build.'/build-evidence.json'),'sbom_sha256'=>self::digest($build.'/sbom.cdx.json')] as $field=>$digest)if($decision[$field]!==$digest)self::fail('Owner decision does not bind exact build.');
        if($decision['domain']==='beta'){
            if($decision['beta_acceptance_sha256']!==null||$betaRaw!==null)self::fail('Beta acceptance unexpected on initial Beta review.');
        }else{
            if($betaRaw===null||$decision['beta_acceptance_sha256']!==hash('sha256',$betaRaw))self::fail('Stable requires explicit signed Beta acceptance.');
            $beta=self::verify($betaRaw,$ownerPem,$ownerPin,'pos-beta-acceptance');
            if(!self::keys($beta,['format','kind','source_commit','archive_sha256','artifact_sha256','beta_release_id','ci_sha256','accepted_at','result_sha256'])||$beta['format']!==1||$beta['source_commit']!==$ci['commit']||$beta['archive_sha256']!==$m['archive_sha256']||$beta['artifact_sha256']!==$ci['artifact']['sha256']||$beta['beta_release_id']!==$m['id']||$beta['ci_sha256']!==hash('sha256',$ciRaw)||!is_int($beta['accepted_at'])||$beta['accepted_at']>$decision['issued_at']||$beta['accepted_at']>$now||!self::hex($beta['result_sha256']))self::fail('Stable promotion must use the exact Beta bytes and acceptance.');
        }
        // Reuse the complete existing app archive/build/SBOM checks. The
        // package approval digest names the signed owner decision, not an
        // unsigned record that an uploader could change.
        $approval=$decision;foreach(['kind','ci_sha256','rollout','beta_acceptance_sha256'] as $key)unset($approval[$key]);
        $tmp=tempnam(sys_get_temp_dir(),'pos-review-');if($tmp===false)self::fail('Cannot create review staging.');
        try{$approvalBytes=PosUpdateTrust::canonical($approval);if(file_put_contents($tmp,$approvalBytes)!==strlen($approvalBytes))self::fail('Cannot write reviewed approval.');$package=PosApplicationPackage::compose($build,$tmp);if($package['approval_sha256']!==hash('sha256',$approvalBytes))self::fail('Review staging was changed.');}
        finally{unlink($tmp);}
        $package['approval_sha256']=hash('sha256',$decisionRaw);
        return ['package'=>$package,'rollout'=>$rollout,'decision_sha256'=>$package['approval_sha256'],'ci_sha256'=>hash('sha256',$ciRaw)]+($scoped===null?[]:['scope_profile'=>'private-app-v2']);
    }
    /**
     * Publication-side verification with an independently provisioned root.
     * The minimum compatibility context is a signed-policy witness only, not
     * a claim about any installed client. Clients still verify their own state.
     */
    public static function publication(array $review,string $rootRaw,string $rootPin,string $catalogRaw,string $packageRaw,string $build,int $now,int $catalogCount=1):array
    {
        $expected=$review['package'];$domain=$expected['domain'];
        $state=PosUpdateTrust::bootstrap($rootRaw,$rootPin,$domain,$now);
        $accepted=PosUpdateTrust::acceptCatalog($rootRaw,$catalogRaw,$state,$now);
        if($catalogCount<1||$catalogCount>16||count($accepted['catalog']['packages'])!==$catalogCount)self::fail('Exact independently reviewed catalog inventory required.');
        $c=$expected['compatibility'];
        $context=['domain'=>$domain,'platform'=>'windows','architecture'=>'x64','manager_version'=>$c['manager_min'],
            'runtime_versions'=>$c['runtime_min'],'schema_version'=>$c['schema_from_min'],
            'sequences'=>['application'=>$c['from_sequence_min'],'manager'=>0,'runtime'=>0,'installer'=>0]];
        $verified=PosUpdateTrust::authorizePackage($rootRaw,$catalogRaw,$packageRaw,$accepted['state'],$context,'application',$now);
        if(PosUpdateTrust::canonical($verified['package'])!==PosUpdateTrust::canonical($expected))self::fail('Signed application differs from exact owner-reviewed metadata.');
        PosUpdateTrust::verifyPayloadFiles($verified['package'],$build.'/release.zip',$build.'/manifest.json');
        return ['catalog'=>$accepted['catalog'],'package'=>$verified['package'],'rollout'=>$review['rollout'],
            'decision_sha256'=>$review['decision_sha256'],'ci_sha256'=>$review['ci_sha256'],
            'catalog_sha256'=>hash('sha256',$catalogRaw),'envelope_sha256'=>hash('sha256',$packageRaw)];
    }

    /** Scope-only expansion must not change a previously observed package envelope. */
    public static function expansion(array $review,string $extensionRaw,string $ownerPem,string $ownerPin,string $rootRaw,string $rootPin,string $priorCatalogRaw,string $catalogRaw,string $packageRaw,string $build,int $now,int $catalogCount=1,int $priorCount=1):array
    {
        if(($review['scope_profile']??null)==='private-app-v2')self::fail('Scoped application acceptance cannot expand to all customers.');
        $v=self::verify($extensionRaw,$ownerPem,$ownerPin,'pos-scope-expansion');
        $old=self::publication($review,$rootRaw,$rootPin,$priorCatalogRaw,$packageRaw,$build,$now,$priorCount);
        $next=self::publication($review,$rootRaw,$rootPin,$catalogRaw,$packageRaw,$build,$now,$catalogCount);
        if(!self::keys($v,['format','kind','package_release_id','original_decision_sha256','prior_catalog_sha256','new_catalog_sha256','package_envelope_sha256','scope','issued_at','expires_at'])
            ||$v['format']!==1||$review['rollout']['mode']!=='pilot'||$v['scope']!=='all'||$v['package_release_id']!==$old['package']['release_id']
            ||$v['original_decision_sha256']!==$review['decision_sha256']||$v['prior_catalog_sha256']!==$old['catalog_sha256']
            ||$v['new_catalog_sha256']!==$next['catalog_sha256']||$v['package_envelope_sha256']!==$old['envelope_sha256']
            ||$next['catalog']['version']<=$old['catalog']['version']||!is_int($v['issued_at'])||!is_int($v['expires_at'])
            ||$v['issued_at']>$now+60||$v['expires_at']<=$now||$v['expires_at']-$v['issued_at']>86400
            ||$next['catalog']['expires_at']>$v['expires_at'])self::fail('Invalid exact scope expansion.');
        $next['rollout']=['mode'=>'all','customers'=>[]];
        $next['scope_expansion_sha256']=hash('sha256',$extensionRaw);
        $next['prior_catalog_sha256']=$old['catalog_sha256'];
        return $next;
    }

}
