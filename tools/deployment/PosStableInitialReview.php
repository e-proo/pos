<?php

declare(strict_types=1);

require_once __DIR__.'/PosFreshInstallerReview.php';

/**
 * Offline owner-workstation first-install candidate review only.
 * Distinct from POS-53 update publication and not included in deployed manager.
 * No private-key generation, installation, portal action or Windows trust.
 */
final class PosStableInitialReview
{
    private const APP=['build-evidence.json','manifest.json','release.zip','sbom.cdx.json'];
    private const MANAGER=['manifest.json','release.zip'];
    private const ROLES=['root-a','root-b','root-c','catalog','package','reviewer','owner','app-publisher'];
    private const SIGNERS=['reviewer','owner','app-publisher','package','catalog'];
    private const SCOPE='owner-workstation-initial-test-only';
    private const LIMIT=1073741824;

    private static function fail(string $m):never{throw new RuntimeException($m);}
    private static function exact(array $a,array $expected):bool{$k=array_keys($a);sort($k,SORT_STRING);sort($expected,SORT_STRING);return $k===$expected;}
    private static function hex(mixed $s,int $n=64):bool{return is_string($s)&&strlen($s)===$n&&ctype_xdigit($s)&&strtolower($s)===$s;}
    private static function hash(string $p):string{
        if(!is_file($p)||is_link($p)||filesize($p)<1||filesize($p)>self::LIMIT)self::fail('Missing or unsafe reviewed candidate file.');
        return hash_file('sha256',$p)?:self::fail('Cannot hash reviewed candidate.');
    }
    private static function pin(string $p,string $expected):void{if(!self::hex($expected)||!hash_equals($expected,self::hash($p)))self::fail('Independent reviewed fingerprint mismatch.');}
    private static function canonicalFile(string $p,int $limit=1048576):array{return PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($p,$limit),$limit);}
    private static function regularDir(string $p):string{
        if(!is_dir($p)||is_link($p)||($r=realpath($p))===false)self::fail('Unsafe input directory.');
        // No ancestor link may redirect an independently reviewed directory.
        $q=rtrim($p,'/\\');while(dirname($q)!==$q){if(is_link($q))self::fail('Linked reviewed ancestor.');$q=dirname($q);}
        return $r;
    }
    private static function names(string $dir,array $expected):void{
        $a=array_values(array_diff(scandir($dir)?:[],['.','..']));sort($a,SORT_STRING);sort($expected,SORT_STRING);
        if($a!==$expected)self::fail('Unexpected reviewed input directory inventory.');
    }
    private static function zipMatches(string $archive,string $folder,array $required,string $pin):void{
        self::pin($archive,$pin);self::names($folder,$required);
        $z=new ZipArchive();if($z->open($archive,ZipArchive::RDONLY)!==true)self::fail('Cannot read reviewed CI artifact.');
        try{
            if($z->numFiles<count($required)||$z->numFiles>count($required)+1)self::fail('Unexpected CI artifact inventory.');
            $seen=[];$total=0;
            for($i=0;$i<$z->numFiles;$i++){
                $st=$z->statIndex($i);$name=$st['name']??null;
                if(!is_string($name)||(!in_array($name,$required,true)&&$name!=='CANDIDATE-PUBLIC.json')||isset($seen[$name])||!is_int($st['size']??null)||$st['size']<1||($total+=$st['size'])>self::LIMIT)self::fail('Unsafe CI artifact entry.');
                $os=0;$attr=0;if(!$z->getExternalAttributesIndex($i,$os,$attr)||($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0&&(($attr>>16)&0170000)!==0100000))self::fail('Nonregular CI artifact entry.');
                $in=$z->getStream($name);if(!$in)self::fail('Cannot stream CI artifact.');
                $h=hash_init('sha256');$count=0;
                try{while(!feof($in)){$s=fread($in,65536);if($s===false||($count+=strlen($s))>$st['size'])self::fail('CI artifact entry size differs.');hash_update($h,$s);}}finally{fclose($in);}
                $digest=hash_final($h);if($count!==$st['size'])self::fail('CI artifact entry size differs.');
                if(in_array($name,$required,true)&&($digest!==self::hash($folder.'/'.$name)||filesize($folder.'/'.$name)!==$count))self::fail('Extracted folder differs from exact reviewed artifact.');
                $seen[$name]=true;
            }
            foreach($required as $name)if(!isset($seen[$name]))self::fail('CI artifact entry missing.');
        }finally{$z->close();}
    }
    private static function fixture(string $dir,bool $fixture):void{
        if(!$fixture)return;
        $tmp=getenv('RUNNER_TEMP');$base=$tmp===false?false:realpath($tmp);
        if(getenv('GITHUB_ACTIONS')!=='true'||$base===false||!str_starts_with($dir,$base.DIRECTORY_SEPARATOR))self::fail('Disposable fixture restricted to hosted CI temporary paths.');
    }
    /** Re-inspect all input bytes and independently pinned public custody/evidence. */
    private static function facts(string $input,string $public,string $rootPin,string $custodyPin,string $evidencePin,int $now,bool $fixture):array{
        $d=self::regularDir($input);$p=self::regularDir($public);self::fixture($d,$fixture);self::fixture($p,$fixture);
        $root=$p.'/root.json';$custody=$p.'/stable-root-public.json';$evidence=$d.'/review-evidence.json';
        self::pin($root,$rootPin);self::pin($custody,$custodyPin);self::pin($evidence,$evidencePin);
        $r=PosUpdateTrust::read($root);
        PosUpdateTrust::bootstrap($r,$rootPin,'stable',$now);
        $c=json_decode(PosUpdateTrust::read($custody,65536),true,32,JSON_THROW_ON_ERROR);
        if(!is_array($c)||($c['state']??null)!==($fixture?'synthetic_stable_root_verified':'owner_stable_root_custody_ready')||($c['fixture_only']??null)!==$fixture||($c['offline_copy_verified']??null)!==(!$fixture)||($c['root_signed']??null)!==true||($c['single_signer_rejected']??null)!==true||($c['encrypted_recovery_pairs_verified']??null)!==8||($c['commercial_approved']??null)!==false||($c['publication_authorized']??null)!==false||($c['root_sha256']??null)!==$rootPin||($c['root_threshold']??null)!==2||($c['root_key_count']??null)!==3||!is_array($c['public_key_ids']??null)||!self::exact($c['public_key_ids'],self::ROLES))self::fail('Independent completed Stable custody proof required.');
        $ids=$c['public_key_ids'];$seen=[];
        foreach(self::ROLES as $role){
            $pem=PosUpdateTrust::read($p.'/'.$role.'.pem',8192);
            if(!self::hex($ids[$role])||$ids[$role]!==PosUpdateTrust::publicKeyId($pem)||$ids[$role]!==self::hash($p.'/'.$role.'.pem')||isset($seen[$ids[$role]]))self::fail('Independent role public key identity mismatch.');
            $seen[$ids[$role]]=true;
        }
        $rootMeta=PosUpdateTrust::payload($r);
        $a=$rootMeta['roles']['root']['keyids'];$b=[$ids['root-a'],$ids['root-b'],$ids['root-c']];sort($a,SORT_STRING);sort($b,SORT_STRING);
        if($a!==$b||$rootMeta['roles']['root']['threshold']!==2||$rootMeta['roles']['catalog']!==['keyids'=>[$ids['catalog']],'threshold'=>1]||$rootMeta['roles']['package']!==['keyids'=>[$ids['package']],'threshold'=>1]||count($rootMeta['keys'])!==5)self::fail('Stable 2-of-3 role separation not confirmed.');
        $e=self::canonicalFile($evidence);
        $fields=['format','kind','repository','branch','reviewed_at','application_commit','manager_commit','installer_commit','application_artifact_sha256','manager_artifact_sha256','checks','license_review_completed'];
        if(!self::exact($e,$fields)||$e['format']!==1||$e['kind']!=='pos-stable-local-initial-ci-review'||$e['repository']!=='e-proo/pos'||$e['branch']!=='pos/development'||!is_int($e['reviewed_at'])||$e['reviewed_at']>$now+60||$e['reviewed_at']<$now-172800||!self::hex($e['application_commit'],40)||!self::hex($e['manager_commit'],40)||!self::hex($e['installer_commit'],40)||$e['license_review_completed']!==true||!is_array($e['checks'])||!self::exact($e['checks'],['application_build','application_acceptance','manager_build','manager_acceptance','installer_security']))self::fail('Independent current candidate evidence and license review required.');
        foreach(['application_build','application_acceptance','manager_build','manager_acceptance','installer_security'] as $name){
            $check=$e['checks'][$name];$commit=str_starts_with($name,'application')?$e['application_commit']:(str_starts_with($name,'manager')?$e['manager_commit']:$e['installer_commit']);
            if(!is_array($check)||!self::exact($check,['commit','run_ids','conclusion'])||$check['commit']!==$commit||$check['conclusion']!=='success'||!is_array($check['run_ids'])||!array_is_list($check['run_ids'])||!$check['run_ids']||count(array_unique($check['run_ids']))!==count($check['run_ids']))self::fail('Incomplete exact local acceptance evidence.');
            foreach($check['run_ids'] as $run)if(!is_int($run)||$run<1)self::fail('Invalid reviewed CI run reference.');
        }
        // Offline helper verifies exact bytes; reviewer is responsible for
        // independently obtaining the recorded CI conclusions and scope.
        $app=self::regularDir($d.'/application');$manager=self::regularDir($d.'/manager');
        self::zipMatches($d.'/application-artifact.zip',$app,self::APP,$e['application_artifact_sha256']);
        self::zipMatches($d.'/manager-artifact.zip',$manager,self::MANAGER,$e['manager_artifact_sha256']);
        $am=PosRelease::inspectUnsignedApplication($app.'/release.zip',$app.'/manifest.json');
        $mm=PosManagerRelease::inspect($manager.'/release.zip',$manager.'/manifest.json');
        if($am['commit']!==$e['application_commit']||$mm['commit']!==$e['manager_commit']||$am['sequence']!==1||$mm['sequence']!==1||!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/D',$am['version']))self::fail('Only neutral-version first-generation app and manager accepted.');
        $build=self::canonicalFile($app.'/build-evidence.json',16777216);
        if(($build['kind']??null)!=='application-build'||($build['source_commit']??null)!==$am['commit']||($build['version']??null)!==$am['version']||($build['sequence']??null)!==1||($build['archive_sha256']??null)!==$am['archive_sha256']||($build['archive_bytes']??null)!==$am['archive_bytes']||($build['file_manifest_sha256']??null)!==self::hash($app.'/manifest.json')||($build['sbom_sha256']??null)!==self::hash($app.'/sbom.cdx.json')||($build['secrets_scan']??null)!=='conservative-payload-scan-passed'||($build['publisher_approval']??null)!=='required'||($build['files']??null)!==count($am['files']))self::fail('Application build receipt or SBOM does not bind exact unsigned bytes.');
        $ctx=self::canonicalFile($d.'/context.json',65536);
        if(!self::exact($ctx,['format','domain','application_sequence','runtime_versions','schema_version'])||$ctx['format']!==1||$ctx['domain']!=='stable'||$ctx['application_sequence']!==1||!is_int($ctx['schema_version'])||$ctx['schema_version']<1||!is_array($ctx['runtime_versions'])||!self::exact($ctx['runtime_versions'],['apache','php','mariadb','vc']))self::fail('Fresh Stable compatibility context required.');
        foreach($ctx['runtime_versions'] as $v)if(!is_string($v)||!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:\.[0-9]+)?\z/D',$v))self::fail('Malformed reviewed runtime version.');
        $versions=[];
        foreach(array_keys($am['files']) as $file){
            if(!preg_match('#\Aapp/Database/Migrations/.*\.php\z#D',$file))continue;
            if(!preg_match('#\Aapp/Database/Migrations/([0-9]{14}|[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6})_[A-Za-z0-9_]+\.php\z#D',$file,$match))self::fail('Unknown packaged migration filename.');
            $versions[]=$match[1];
        }
        if(PosApplicationPlan::migrationVersion($versions)!==$ctx['schema_version'])self::fail('Reviewed schema differs from exact signed-app migration inventory.');
        return ['root_sha256'=>$rootPin,'custody_receipt_sha256'=>$custodyPin,'review_evidence_sha256'=>$evidencePin,'context_sha256'=>self::hash($d.'/context.json'),
            'runtime_manifest_sha256'=>self::hash($d.'/runtime-manifest.json'),'public_key_ids'=>$ids,
            'application'=>['release_id'=>$am['id'],'version'=>$am['version'],'source_commit'=>$am['commit'],'sequence'=>1,'archive_sha256'=>$am['archive_sha256'],'archive_bytes'=>$am['archive_bytes'],'manifest_sha256'=>self::hash($app.'/manifest.json'),'build_evidence_sha256'=>self::hash($app.'/build-evidence.json'),'sbom_sha256'=>self::hash($app.'/sbom.cdx.json'),'ci_artifact_sha256'=>$e['application_artifact_sha256'],'ci_build_runs'=>$e['checks']['application_build']['run_ids']],
            'manager'=>['release_id'=>$mm['id'],'version'=>$mm['version'],'source_commit'=>$mm['commit'],'sequence'=>1,'archive_sha256'=>$mm['archive_sha256'],'archive_bytes'=>$mm['archive_bytes'],'manifest_sha256'=>self::hash($manager.'/manifest.json'),'ci_artifact_sha256'=>$e['manager_artifact_sha256'],'ci_build_runs'=>$e['checks']['manager_build']['run_ids']],
            'installer_source_commit'=>$e['installer_commit'],'context'=>$ctx,'root_expires_at'=>$rootMeta['expires_at']];
    }
    /** Prepare facts for reviewer/owner to independently examine and pin. */
    public static function prepare(string $input,string $public,string $rootPin,string $custodyPin,string $evidencePin,int $now,bool $fixture=false):array{
        $facts=self::facts($input,$public,$rootPin,$custodyPin,$evidencePin,$now,$fixture);
        $expiry=min($facts['root_expires_at'],$now+7*86400);
        if($expiry<=$now+60)self::fail('Stable root expiry too near for first-install candidate.');
        return ['format'=>1,'kind'=>'pos-stable-local-initial-review-plan','scope'=>self::SCOPE,'domain'=>'stable','commercial_approved'=>false,'publication_authorized'=>false,'issued_at'=>$now,'expires_at'=>$expiry,'facts'=>$facts];
    }
    public static function verifyPlan(string $planRaw,string $pin,string $input,string $public,int $now,bool $fixture=false):array{
        if(!self::hex($pin)||hash('sha256',$planRaw)!==$pin)self::fail('Independent exact initial review plan pin mismatch.');
        $plan=PosUpdateTrust::decodeCanonical($planRaw);
        if(!self::exact($plan,['format','kind','scope','domain','commercial_approved','publication_authorized','issued_at','expires_at','facts'])||$plan['format']!==1||$plan['kind']!=='pos-stable-local-initial-review-plan'||$plan['domain']!=='stable'||$plan['scope']!==self::SCOPE||$plan['commercial_approved']!==false||$plan['publication_authorized']!==false||!is_int($plan['issued_at'])||!is_int($plan['expires_at'])||$plan['issued_at']>$now+60||$plan['expires_at']<=$now||$plan['expires_at']-$plan['issued_at']>7*86400||!is_array($plan['facts']))self::fail('Expired or unauthorized local first-install review plan.');
        $f=$plan['facts'];
        $actual=self::facts($input,$public,$f['root_sha256'],$f['custody_receipt_sha256'],$f['review_evidence_sha256'],$now,$fixture);
        if(PosUpdateTrust::canonical($actual)!==PosUpdateTrust::canonical($f)||$plan['expires_at']>$actual['root_expires_at'])self::fail('Reviewed first-install inputs changed.');
        return $plan;
    }
    private static function unlock(string $path,string $pass,string $id):OpenSSLAsymmetricKey{
        $pem=PosUpdateTrust::read($path,65536);
        if(!str_starts_with($pem,'-----BEGIN ENCRYPTED PRIVATE KEY-----')||strlen($pass)<16||strlen($pass)>128||preg_match('/[\x00-\x1f\x7f]/',$pass))self::fail('Encrypted offline role key and valid local passphrase required.');
        try{$key=@openssl_pkey_get_private($pem,$pass);if(!$key||PosUpdateTrust::publicKeyId(openssl_pkey_get_details($key)['key']??'')!==$id)self::fail('Cannot unlock the independently pinned signing role.');return $key;}
        finally{if(function_exists('sodium_memzero')){sodium_memzero($pem);sodium_memzero($pass);}unset($pem,$pass);}
    }
    private static function signRecord(string $kind,string $payload,OpenSSLAsymmetricKey $key,string $pem,string $id):string{
        $prefix="POS-STABLE-LOCAL-FIRST-INSTALL-v1:".$kind."\n";
        if(!openssl_sign($prefix.$payload,$sig,$key,OPENSSL_ALGO_SHA256)||openssl_verify($prefix.$payload,$sig,$pem,OPENSSL_ALGO_SHA256)!==1)self::fail('Independent local review role signature failed.');
        return PosUpdateTrust::canonical(['kind'=>$kind,'key_id'=>$id,'payload'=>base64_encode($payload),'signature'=>base64_encode($sig)]);
    }
    private static function put(string $path,string $data):void{
        $f=fopen($path,'xb');if(!$f)self::fail('Cannot exclusively create initial candidate output.');
        try{if(fwrite($f,$data)!==strlen($data)||!fflush($f))self::fail('Cannot persist initial candidate output.');}finally{fclose($f);}
    }
    private static function copy(string $from,string $to,string $pin):void{
        self::pin($from,$pin);$out=fopen($to,'xb');$in=fopen($from,'rb');
        if(!$out||!$in)self::fail('Cannot copy reviewed candidate bytes.');
        try{if(stream_copy_to_stream($in,$out)!==filesize($from)||!fflush($out))self::fail('Cannot copy exact candidate bytes.');}finally{fclose($in);fclose($out);}
        self::pin($to,$pin);
    }
    /** Owner-only candidate signing. No operation authorizes production deployment. */
    public static function sign(string $planRaw,string $pin,string $input,string $public,string $keyDir,string $output,array $passphrases,int $now,bool $fixture=false):array{
        $plan=self::verifyPlan($planRaw,$pin,$input,$public,$now,$fixture);$f=$plan['facts'];$ids=$f['public_key_ids'];
        $k=self::regularDir($keyDir);$d=self::regularDir($input);$p=self::regularDir($public);
        self::fixture($k,$fixture);
        if(!self::exact($passphrases,self::SIGNERS))self::fail('Exact signing role passphrases required.');
        $parent=self::regularDir(dirname($output));
        self::fixture($parent,$fixture);
        $target=$parent.DIRECTORY_SEPARATOR.basename($output);
        if(file_exists($target)||is_link($target)||str_starts_with($target,$k.DIRECTORY_SEPARATOR)||str_starts_with($target,$p.DIRECTORY_SEPARATOR)||str_starts_with($target,$d.DIRECTORY_SEPARATOR))self::fail('Dedicated new local candidate output required.');
        $unlocked=[];
        try{
            foreach(self::SIGNERS as $role){
                $roleDir=self::regularDir($k.'/'.$role);
                self::names($roleDir,['key-id.txt','private.pem','public.pem']);
                self::pin($roleDir.'/public.pem',$ids[$role]);
                $unlocked[$role]=self::unlock($roleDir.'/private.pem',$passphrases[$role],$ids[$role]);
            }
            $review=self::signRecord('review-plan',$planRaw,$unlocked['reviewer'],PosUpdateTrust::read($p.'/reviewer.pem',8192),$ids['reviewer']);
            $decisionRaw=PosUpdateTrust::canonical(['format'=>1,'kind'=>'pos-stable-local-initial-owner-decision','scope'=>self::SCOPE,'plan_sha256'=>$pin,'review_sha256'=>hash('sha256',$review),'issued_at'=>$now,'expires_at'=>$plan['expires_at'],'commercial_approved'=>false,'publication_authorized'=>false]);
            $decision=self::signRecord('owner-decision',$decisionRaw,$unlocked['owner'],PosUpdateTrust::read($p.'/owner.pem',8192),$ids['owner']);
            $mm=$f['manager'];$ctx=$f['context'];
            $package=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'stable','root_version'=>1,'issued_at'=>$now,'expires_at'=>$plan['expires_at'],
              'release_id'=>$mm['release_id'],'version'=>$mm['version'],'source_commit'=>$mm['source_commit'],'sequence'=>1,'package_type'=>'manager','visibility'=>'private',
              'approval_sha256'=>hash('sha256',$decision),'notes'=>'Exact initial-generation owner-workstation candidate only; not publication authorization.',
              'archive_sha256'=>$mm['archive_sha256'],'archive_bytes'=>$mm['archive_bytes'],'file_manifest_sha256'=>$mm['manifest_sha256'],
              'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'0.0.0','manager_max'=>'0.0.0','runtime_min'=>$ctx['runtime_versions'],'runtime_max'=>$ctx['runtime_versions'],'schema_from_min'=>$ctx['schema_version'],'schema_from_max'=>$ctx['schema_version'],'schema_to'=>$ctx['schema_version'],'migration'=>'none','from_sequence_min'=>0,'from_sequence_max'=>0]];
            $signedPackage=PosUpdateTrust::sign($package,$unlocked['package']);
            $catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'stable','version'=>1,'root_version'=>1,'issued_at'=>$now,'expires_at'=>$plan['expires_at'],
              'packages'=>[['release_id'=>$mm['release_id'],'package_type'=>'manager','sequence'=>1,'visibility'=>'private','envelope_sha256'=>hash('sha256',$signedPackage),'archive_bytes'=>$mm['archive_bytes'],'archive_sha256'=>$mm['archive_sha256']]]],$unlocked['catalog']);
            $appManifest=PosUpdateTrust::read($d.'/application/manifest.json',16777216);
            if(hash('sha256',$appManifest)!==$f['application']['manifest_sha256']||!openssl_sign($appManifest,$signature,$unlocked['app-publisher'],OPENSSL_ALGO_SHA256))self::fail('Exact application manifest signature failed.');
            $stage=$parent.DIRECTORY_SEPARATOR.'.stable-initial-'.bin2hex(random_bytes(10));
            if(!mkdir($stage,0700)||!mkdir($stage.'/application',0700)||!mkdir($stage.'/manager-1',0700))self::fail('Cannot create unique initial assembly staging.');
            try{
                self::copy($d.'/application/release.zip',$stage.'/application/release.zip',$f['application']['archive_sha256']);
                self::copy($d.'/application/manifest.json',$stage.'/application/manifest.json',$f['application']['manifest_sha256']);
                self::put($stage.'/application/manifest.sig',base64_encode($signature));
                self::copy($p.'/app-publisher.pem',$stage.'/publisher-public.pem',$ids['app-publisher']);
                self::copy($p.'/root.json',$stage.'/root.json',$f['root_sha256']);
                self::copy($d.'/context.json',$stage.'/context.json',$f['context_sha256']);
                self::copy($d.'/manager/release.zip',$stage.'/manager-1/release.zip',$mm['archive_sha256']);
                self::copy($d.'/manager/manifest.json',$stage.'/manager-1/manifest.json',$mm['manifest_sha256']);
                self::put($stage.'/manager-1/package.json',$signedPackage);self::put($stage.'/manager-1/catalog.json',$catalog);
                $appProof=PosRelease::verify($stage.'/application/release.zip',$stage.'/application/manifest.json',$stage.'/application/manifest.sig',$stage.'/publisher-public.pem');
                $managerProof=PosFreshManagerPreflight::verify(PosUpdateTrust::read($stage.'/root.json'),$f['root_sha256'],'stable',PosUpdateTrust::read($stage.'/context.json',65536),$f['context_sha256'],$stage.'/manager-1',$now);
                if(!$appProof['verified']||$appProof['id']!==$f['application']['release_id']||$appProof['sequence']!==1||$managerProof['manager_id']!==$mm['release_id']||$managerProof['manager_sequence']!==1||$managerProof['payload_verified']!==true)self::fail('Independent first-install candidate verification failed.');
                self::verifyPlan($planRaw,$pin,$input,$public,$now,$fixture);
                self::put($stage.'/review-plan.json',$planRaw);self::put($stage.'/reviewer-record.json',$review);self::put($stage.'/owner-record.json',$decision);
                $proof=['state'=>'owner_stable_initial_candidate_signed','fixture_only'=>$fixture,'scope'=>self::SCOPE,'domain'=>'stable','commercial_approved'=>false,'publication_authorized'=>false,'installed'=>false,'actual_machine_verified'=>false,'plan_sha256'=>$pin,'review_sha256'=>hash('sha256',$review),'owner_decision_sha256'=>hash('sha256',$decision),'application_release'=>$appProof['id'],'application_archive_sha256'=>$f['application']['archive_sha256'],'application_manifest_sha256'=>$f['application']['manifest_sha256'],'manager'=>$managerProof,'publisher_key_sha256'=>$ids['app-publisher'],'root_sha256'=>$f['root_sha256'],'runtime_manifest_sha256'=>$f['runtime_manifest_sha256'],'context_sha256'=>$f['context_sha256'],'expires_at'=>$plan['expires_at']];
                self::put($stage.'/INITIAL-PUBLIC.json',PosUpdateTrust::canonical($proof));
                if(file_exists($target)||is_link($target)||!rename($stage,$target))self::fail('Cannot publish new local candidate directory.');
                return $proof;
            }finally{
                if(is_dir($stage)&&!is_link($stage)){
                    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
                    foreach($it as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}rmdir($stage);
                }
            }
        }finally{
            foreach($passphrases as &$pass)if(is_string($pass)&&function_exists('sodium_memzero'))sodium_memzero($pass);unset($pass,$unlocked);
        }
    }
}
