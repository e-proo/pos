<?php

declare(strict_types=1);

require_once __DIR__.'/PosApplicationPackage.php';

/**
 * Trusted local application adapter for the update engine. No service/DB mutation.
 * Installed-state and pinned trust are read from fixed protected paths, never
 * from the downloaded package. The native manager owns ACL/reparse-point checks.
 */
final class PosApplicationPlan
{
    private const CONTRACT_FILES=['.env.example','composer.lock','spark','public/.htaccess'];
    private const CONTRACT_DIRS=['app/Config','app/Database/Migrations'];
    private static function fail(string $message):never{throw new RuntimeException($message);}
    private static function protectedPath(string $root,string $path,bool $directory=false):string
    {
        $item=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$path);
        if(is_link($item)||($directory?!is_dir($item):!is_file($item))||($real=realpath($item))===false||!str_starts_with($real,$root.DIRECTORY_SEPARATOR))self::fail('Missing or unsafe protected update path: '.$path);
        return $real;
    }

    /** One numeric schema watermark, derived from the actual migration ledger. */
    public static function migrationVersion(array $versions):int
    {
        $max=0;
        foreach($versions as $v){
            if(!is_string($v)||!preg_match('/\A(?:[0-9]{14}|[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6})\z/D',$v))self::fail('Unrecognized migration ledger version; review required.');
            $n=(int)str_replace('-','',$v);if($n<=0)self::fail('Invalid migration timestamp.');$max=max($max,$n);
        }
        if($max===0)self::fail('No applied migration ledger; review initialization.');
        return $max;
    }

    /** Strict fast-path proof: any changed config, loader, dependencies or migrations refuses fast. */
    public static function contractFingerprint(string $release):string
    {
        if(is_link($release)||($root=realpath($release))===false||!is_dir($root))self::fail('Missing release contract.');
        $files=[];
        foreach(self::CONTRACT_FILES as $path)$files[$path]=hash_file('sha256',self::protectedPath($root,$path));
        foreach(self::CONTRACT_DIRS as $base){
            $dir=self::protectedPath($root,$base,true);
            $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
            foreach($it as $entry){
                if($entry->isLink()||realpath($entry->getPathname())!==$entry->getPathname())self::fail('Unsafe release contract entry.');
                if($entry->isDir())continue;
                if(!$entry->isFile())self::fail('Unexpected contract entry.');
                $path=str_replace(DIRECTORY_SEPARATOR,'/',substr($entry->getPathname(),strlen($root)+1));
                $files[$path]=hash_file('sha256',self::protectedPath($root,$path));
            }
        }
        foreach($files as $digest)if(!is_string($digest))self::fail('Cannot hash application contract.');
        ksort($files,SORT_STRING);
        // Paths contain slash and are not signed-object keys, so encode rows.
        $records=[];foreach($files as $path=>$digest)$records[]=['path'=>$path,'sha256'=>$digest];
        return hash('sha256',PosUpdateTrust::canonical($records));
    }

    public static function choose(array $metadata,string $active,string $candidate,int $measuredSchema):array
    {
        $compat=$metadata['compatibility']??null;
        if(!is_array($compat)||!is_int($compat['schema_to']??null)||!in_array($compat['migration']??null,['none','schema','data'],true))self::fail('Missing signed migration policy.');
        $before=self::contractFingerprint($active);$after=self::contractFingerprint($candidate);
        $same=hash_equals($before,$after);
        if($compat['migration']==='none'){
            if(!$same||$compat['schema_to']!==$measuredSchema)self::fail('Fast update contract differs; publish reviewed comprehensive metadata, never silently migrate.');
            $mode='fast';
        }else{
            if($compat['schema_to']<$measuredSchema)self::fail('Schema downgrade prohibited.');
            $mode='comprehensive';
        }
        return ['mode'=>$mode,'schema_from'=>$measuredSchema,'schema_to'=>$compat['schema_to'],'migration'=>$compat['migration'],'active_contract_sha256'=>$before,'candidate_contract_sha256'=>$after];
    }

    public static function local(string $installation,int $measuredSchema):array
    {
        if(is_link($installation)||($root=realpath($installation))===false)self::fail('Installation unavailable.');
        $descriptor=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read(self::protectedPath($root,'control/update-trust.json'),65536),65536);
        $state=json_decode(PosUpdateTrust::read(self::protectedPath($root,'control/installed.json'),65536),true,16,JSON_THROW_ON_ERROR);
        if(($descriptor['format']??null)!==1||!in_array($descriptor['domain']??null,['beta','stable'],true)||!is_string($descriptor['anchor_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$descriptor['anchor_sha256']))self::fail('No independently provisioned Beta/Stable trust; do not replace legacy trust.');
        if(($state['state']??null)!=='ready_local_only'||!is_int($state['sequence']??null)||!is_string($state['release']??null)||!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}\z/D',$state['release']))self::fail('Invalid protected installed generation.');
        if(isset($state['trust_domain'])&&$state['trust_domain']!==$descriptor['domain'])self::fail('Installed trust domain differs from pinned descriptor.');
        $recorded=$state['schema_version']??$descriptor['initial_schema_version']??null;
        if($recorded!==$measuredSchema)self::fail('Measured migration ledger disagrees with installed generation; review before updating.');
        $context=['domain'=>$descriptor['domain'],'platform'=>'windows','architecture'=>'x64','manager_version'=>$descriptor['manager_version']??null,
            'runtime_versions'=>$descriptor['runtime_versions']??null,'schema_version'=>$measuredSchema,
            'sequences'=>['application'=>$state['sequence'],'manager'=>$descriptor['manager_sequence']??null,'runtime'=>$descriptor['runtime_sequence']??null,'installer'=>$descriptor['installer_sequence']??null]];
        return ['root'=>$root,'state'=>$state,'context'=>$context,'anchor'=>$descriptor['anchor_sha256'],
            'trust'=>self::protectedPath($root,'control/update-trust',true),'stage'=>self::protectedPath($root,'control/update-candidates',true),
            'active'=>self::protectedPath($root,'releases/'.$state['release'],true)];
    }

    /** Accept online catalog using the same protected root and ledger as offline import. */
    public static function acceptCatalog(string $installation,string $catalog,int $schema,int $now):array
    {
        $context=self::local($installation,$schema);
        $accepted=PosUpdateTrustStore::acceptCatalog($context['trust'],$context['anchor'],PosUpdateTrust::read($catalog),$now);
        return ['catalog'=>$accepted['catalog']];
    }

    /** Signed release details for the local maintenance center; no staging or activation. */
    public static function preview(string $installation,string $catalog,string $package,int $schema,int $now,?string $manifest=null):array
    {
        $x=self::local($installation,$schema);
        $raw=PosUpdateTrust::read($package);
        $signed=PosUpdateTrust::read($catalog);
        $result=$manifest===null?PosUpdateTrustStore::previewApplication($x['trust'],$x['anchor'],$signed,$raw,$x['context'],$now):PosUpdateTrustStore::previewApplicationManifest($x['trust'],$x['anchor'],$signed,$raw,$x['context'],$manifest,$now);
        $v=$result['package'];
        return array_intersect_key($result,array_flip(['expanded_bytes','file_count']))+['id'=>$v['release_id'],'version'=>$v['version'],'sequence'=>$v['sequence'],'notes'=>$v['notes'],
            'archive_bytes'=>$v['archive_bytes'],'archive_sha256'=>$v['archive_sha256'],'envelope_sha256'=>hash('sha256',$raw),
            'migration'=>$v['compatibility']['migration'],'compatible'=>true,'payload_verified'=>false,'active'=>false];
    }

    /** Verify against current signed catalogs, stage/reuse exact inactive candidate and classify. */
    public static function prepare(string $installation,string $delivery,int $schema,int $now):array
    {
        if(file_exists($installation.'/control/runtime-pending.json')||is_link($installation.'/control/runtime-pending.json'))self::fail('Runtime maintenance pending; recover it first.');
        $x=self::local($installation,$schema);$b=PosApplicationPackage::bundle($delivery);
        // Check signed manifest before any candidate staging or package observation.
        // Native admission additionally measures actual DB/media/transfer capacity.
        $size=PosUpdateTrustStore::previewApplicationManifest($x['trust'],$x['anchor'],$b['catalog'],$b['package'],$x['context'],$b['manifest'],$now);
        $free=disk_free_space($x['stage']);
        if(PHP_OS_FAMILY==='Windows'&&($free===false||$free<2147483648+2*$size['expanded_bytes']))self::fail('Insufficient disk space for verified application staging and live store reserve.');
        $verified=PosUpdateTrustStore::prepareApplication($x['trust'],$x['anchor'],$b['catalog'],$b['package'],$x['context'],$b['archive'],$b['manifest'],null,$now);
        $p=PosUpdateTrust::payload($b['package']);
        $target=$x['stage'].DIRECTORY_SEPARATOR.$p['release_id'];
        if(file_exists($target)||is_link($target)){
            PosUpdateTrustStore::recheckApplication($x['trust'],$x['anchor'],$b['catalog'],$b['package'],$x['context'],$x['stage'],$now);
        }else{
            PosUpdateTrustStore::prepareApplication($x['trust'],$x['anchor'],$b['catalog'],$b['package'],$x['context'],$b['archive'],$b['manifest'],$x['stage'],$now);
        }
        $plan=self::choose($p,$x['active'],$target,$schema);
        return $plan+['id'=>$p['release_id'],'sequence'=>$p['sequence'],'candidate_path'=>$target,'archive_sha256'=>$p['archive_sha256'],
          'version'=>$p['version'],'notes'=>$p['notes'],'archive_bytes'=>$p['archive_bytes'],'domain'=>$x['context']['domain'],'package_sha256'=>hash('sha256',$b['package']),'catalog_sha256'=>hash('sha256',$b['catalog']),'catalog_version'=>$verified['state']['catalog_version'],'active'=>false];
    }

    /** Immediately before switching: verify the same bytes under current trust, not a remembered green check. */
    public static function recheck(string $installation,string $catalogPath,string $packagePath,int $schema,int $now):array
    {
        if(file_exists($installation.'/control/runtime-pending.json')||is_link($installation.'/control/runtime-pending.json'))self::fail('Runtime maintenance pending; recover it first.');
        $x=self::local($installation,$schema);
        $catalog=PosUpdateTrust::read($catalogPath);$package=PosUpdateTrust::read($packagePath);
        $v=PosUpdateTrustStore::recheckApplication($x['trust'],$x['anchor'],$catalog,$package,$x['context'],self::protectedPath($x['root'],'releases',true),$now);
        $p=PosUpdateTrust::payload($package);
        return self::choose($p,$x['active'],self::protectedPath($x['root'],'releases/'.$p['release_id'],true),$schema)+['id'=>$p['release_id'],'sequence'=>$p['sequence'],'package_sha256'=>hash('sha256',$package),'catalog_sha256'=>hash('sha256',$catalog),'verified'=>$v['candidate']['verified']];
    }
}
