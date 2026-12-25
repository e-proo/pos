<?php

declare(strict_types=1);
require_once __DIR__.'/PosManagerBaseReview.php';

/**
 * Disposable native acceptance preparation only. The previous released
 * archive is copied byte-for-byte; it is not rebuilt from today's source.
 * Both deliveries receive isolated ephemeral lab signatures so a native
 * Windows run never obtains any production signing material. Nothing here
 * is candidate acceptance, publication, or production bootstrap.
 */
final class PosManagerCandidateLab
{
    private static function fail(string $message):never{throw new RuntimeException($message);}
    private static function write(string $path,string $content):void{
        $f=fopen($path,'xb');if(!$f)self::fail('Lab output must be new and complete.');
        try{if(fwrite($f,$content)!==strlen($content)||!fflush($f)||(function_exists('fsync')&&!fsync($f)))self::fail('Cannot persist complete lab metadata.');}finally{fclose($f);}
    }
    private static function key():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:self::fail('Cannot generate ephemeral lab signing keys.');}
    private static function pem(OpenSSLAsymmetricKey $key):string{return openssl_pkey_get_details($key)['key']??self::fail('Cannot read ephemeral public key.');}
    private static function id(OpenSSLAsymmetricKey $key):string{return PosUpdateTrust::publicKeyId(self::pem($key));}
    private static function copyPayload(string $src,string $dest,array $m):void{
        if(!mkdir($dest,0700))self::fail('New lab delivery directory required.');
        foreach(['manifest.json','release.zip'] as $name){
            $in=fopen($src.'/'.$name,'rb');$out=fopen($dest.'/'.$name,'xb');
            if(!$in||!$out){if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);self::fail('Cannot create exact new lab copy.');}
            try{if(stream_copy_to_stream($in,$out)!==filesize($src.'/'.$name)||!fflush($out)||(function_exists('fsync')&&!fsync($out)))self::fail('Lab copy incomplete.');}finally{fclose($out);fclose($in);}
            if(hash_file('sha256',$src.'/'.$name)!==hash_file('sha256',$dest.'/'.$name))self::fail('Previous or candidate bytes changed during lab copy.');
        }
        if(PosManagerRelease::inspect($dest.'/release.zip',$dest.'/manifest.json')!==$m)self::fail('Copied manager payload differs from inspected package.');
    }
    public static function prepare(string $baseFolder,string $root,string $rootPin,string $domain,string $ciRaw,string $ownerRaw,string $reviewPem,string $reviewPin,string $ownerPem,string $ownerPin,string $candidateCommit,string $candidateVersion,int $candidateSequence,string $source,string $output,int $epoch,array $runtime,int $schema,int $now,?string $applicationSource=null):array
    {
        $proof=PosManagerBaseReview::verify($baseFolder,$root,$rootPin,$domain,$ciRaw,$ownerRaw,$reviewPem,$reviewPin,$ownerPem,$ownerPin,$candidateCommit,$candidateVersion,$candidateSequence,$now);
        $k=array_keys($runtime);sort($k,SORT_STRING);
        if($k!==['apache','mariadb','php','vc']||$schema<=0)self::fail('Explicit native test runtime/schema context required.');
        foreach($runtime as $version)if(!is_string($version)||strlen($version)>40||!preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2,3}\z/D',$version))self::fail('Invalid lab runtime version.');
        if(is_link($output)||!is_dir($output)||array_diff(scandir($output)?:[],['.','..']))self::fail('Use a new empty external candidate lab workspace.');
        $out=realpath($output)?:self::fail('Missing candidate lab workspace.');
        $base=PosManagerRelease::inspect($baseFolder.'/release.zip',$baseFolder.'/manifest.json');
        if($base['archive_sha256']!==$proof['base_archive_sha256']||hash_file('sha256',$baseFolder.'/manifest.json')!==$proof['base_manifest_sha256'])self::fail('Approved previous manager bytes changed after verification.');
        // The fixed CI entrypoint independently binds this source checkout to
        // the exact candidate commit. No modifications or marker are added.
        $candidate=PosManagerRelease::build($source,$candidateVersion,$candidateCommit,$candidateSequence,$out,$epoch);
        $target=PosManagerRelease::inspect($candidate['directory'].'/release.zip',$candidate['directory'].'/manifest.json');
        $oldDir=$out.'/base-delivery';$newDir=$out.'/candidate-delivery';
        self::copyPayload($baseFolder,$oldDir,$base);
        self::copyPayload($candidate['directory'],$newDir,$target);
        // Reverify the copied bytes against the verified original digest.
        if(hash_file('sha256',$oldDir.'/manifest.json')!==$proof['base_manifest_sha256']||hash_file('sha256',$oldDir.'/release.zip')!==$proof['base_archive_sha256'])self::fail('Approved original prior bytes did not survive the copy.');
        $rk=self::key();$ck=self::key();$pk=self::key();
        $signedRoot=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,
            'keys'=>array_map(static fn($key)=>['id'=>self::id($key),'pem'=>self::pem($key)],[$rk,$ck,$pk]),'roles'=>['root'=>['keyids'=>[self::id($rk)],'threshold'=>1],'catalog'=>['keyids'=>[self::id($ck)],'threshold'=>1],'package'=>['keyids'=>[self::id($pk)],'threshold'=>1]]],$rk);
        $labPin=hash('sha256',$signedRoot);
        if($labPin===$rootPin)self::fail('Lab trust cannot equal publication trust.');
        self::write($out.'/lab-root.json',$signedRoot);
        $sign=static function(string $dir,array $m,string $type,string $from,string $to,int $seq)use($runtime,$schema,$now,$pk,$proof):array{
            $p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'beta','root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,'release_id'=>$m['id'],'version'=>$m['version'],'sequence'=>$m['sequence'],'source_commit'=>$m['commit'],'package_type'=>$type,'visibility'=>'private','approval_sha256'=>$proof['base_owner_sha256'],'notes'=>'Disposable isolated native candidate acceptance; NOT a production package.',
                'archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>hash_file('sha256',$dir.'/manifest.json'),'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>$from,'manager_max'=>$to,'runtime_min'=>$runtime,'runtime_max'=>$runtime,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>$seq,'from_sequence_max'=>$seq]];
            $env=PosUpdateTrust::sign($p,$pk);
            self::write($dir.'/package.json',$env);
            return ['dir'=>$dir,'envelope'=>$env,'type'=>$type,'entry'=>['release_id'=>$p['release_id'],'package_type'=>$type,'sequence'=>$p['sequence'],'visibility'=>'private','envelope_sha256'=>hash('sha256',$env),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']]];
        };
        $catalog=static function(array $deliveries,int $version)use($ck,$now,$signedRoot,$labPin):string{
            $c=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>$version,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>array_column($deliveries,'entry')],$ck);
            $s=PosUpdateTrust::bootstrap($signedRoot,$labPin,'beta',$now);PosUpdateTrust::acceptCatalog($signedRoot,$c,$s,$now);
            foreach($deliveries as $d)self::write($d['dir'].'/catalog.json',$c);
            return $c;
        };
        $context=static fn(string $manager,int $sequence):array=>['domain'=>'beta','platform'=>'windows','architecture'=>'x64','manager_version'=>$manager,'runtime_versions'=>$runtime,'schema_version'=>$schema,'sequences'=>['application'=>1,'manager'=>$sequence,'runtime'=>1,'installer'=>1]];
        $verify=static function(array $delivery,string $catalog,array $installed)use($signedRoot,$labPin,$now):void{
            $s=PosUpdateTrust::bootstrap($signedRoot,$labPin,'beta',$now);$a=PosUpdateTrust::acceptCatalog($signedRoot,$catalog,$s,$now);
            $v=PosUpdateTrust::authorizePackage($signedRoot,$catalog,$delivery['envelope'],$a['state'],$installed,$delivery['type'],$now);
            $dir=$delivery['dir'];
            if($delivery['type']==='manager')PosManagerRelease::verifyBound($dir.'/release.zip',$dir.'/manifest.json',$v['package']);
            else {
                $m=PosRelease::inspectUnsignedApplication($dir.'/release.zip',$dir.'/manifest.json');
                if($m['archive_sha256']!==$v['package']['archive_sha256']||hash_file('sha256',$dir.'/manifest.json')!==$v['package']['file_manifest_sha256']||$m['id']!==$v['package']['release_id'])self::fail('Application dependency probe bytes differ.');
            }
        };
        // A disposable bootstrap may install the already approved prior
        // sequence under LAB trust. The actual target must use the exact
        // preceding manager version and sequence.
        $prior=$sign($oldDir,$base,'manager','0.0.0','0.0.0',0);
        $initialCatalog=$catalog([$prior],1);
        $verify($prior,$initialCatalog,$context('0.0.0',0));
        $candidateDelivery=$sign($newDir,$target,'manager',$base['version'],$base['version'],$base['sequence']);
        $deliveries=[$candidateDelivery];$applicationProof=[];
        // Only controlled CI supplies the exact compiled checkout. This
        // probe uses distinct lab-only version/sequence, never commercial.
        if($applicationSource!==null){
            $app=PosApplicationPackage::build($applicationSource,'3.4.5-beta-lab-manager-probe',$candidateCommit,2,$out,$epoch);
            $appPayload=PosRelease::inspectUnsignedApplication($app['directory'].'/release.zip',$app['directory'].'/manifest.json');
            $probeDir=$out.'/app-dependency-delivery';
            if(!mkdir($probeDir,0700))self::fail('New application dependency delivery required.');
            foreach(['manifest.json','release.zip'] as $name){
                if(!copy($app['directory'].'/'.$name,$probeDir.'/'.$name)||hash_file('sha256',$app['directory'].'/'.$name)!==hash_file('sha256',$probeDir.'/'.$name))self::fail('Exact application dependency bytes could not be copied.');
            }
            $appDelivery=$sign($probeDir,$appPayload,'application',$candidateVersion,$candidateVersion,1);
            // One immutable aggregate catalog lets a test verify/reject the
            // app before update without requiring a rollback of catalog state.
            $deliveries=[$appDelivery,$candidateDelivery];
            $applicationProof=['dependency_app_manifest_sha256'=>hash_file('sha256',$probeDir.'/manifest.json'),'dependency_app_archive_sha256'=>$appPayload['archive_sha256'],'dependency_app_sequence'=>2,'dependency_app_required_manager'=>$candidateVersion];
        }
        $targetCatalog=$catalog($deliveries,2);
        $verify($candidateDelivery,$targetCatalog,$context($base['version'],$base['sequence']));
        if(isset($appDelivery)){
            $denied=false;try{$verify($appDelivery,$targetCatalog,$context($base['version'],$base['sequence']));}catch(RuntimeException $error){$denied=str_contains(strtolower($error->getMessage()),'manager');}
            if(!$denied)self::fail('Previous manager unexpectedly authorized dependent application.');
            $verify($appDelivery,$targetCatalog,$context($candidateVersion,$candidateSequence));
        }
        $result=$proof+$applicationProof+['commercial'=>false,'lab_root_sha256'=>$labPin,'target_manifest_sha256'=>$candidate['manifest_sha256'],'target_archive_sha256'=>$candidate['archive_sha256'],'test_runtime_versions'=>$runtime,'test_schema_version'=>$schema,'native_run_required'=>true];
        self::write($out.'/candidate-lab-input.json',PosUpdateTrust::canonical($result));
        return $result;
    }
}
