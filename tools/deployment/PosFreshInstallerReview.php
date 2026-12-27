<?php

declare(strict_types=1);
require_once __DIR__.'/PosFreshManagerPreflight.php';
require_once __DIR__.'/PosApplicationPlan.php';

/** Review previously inventory-pinned offline distribution and reviewed initial
 * compatibility context. No setup, schema migration, trust write or execution
 * of the application's files. Actual Windows runtime must still be measured. */
final class PosFreshInstallerReview
{
    private static function pin(string $path,string $expected,int $limit):string{
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$expected))throw new RuntimeException('Independent fingerprint required.');
        $raw=PosUpdateTrust::read($path,$limit);
        if(!hash_equals($expected,hash('sha256',$raw)))throw new RuntimeException('Reviewed input fingerprint mismatch.');
        return $raw;
    }

    public static function verify(string $distribution,string $release,string $runtimePin,string $publisherPin,string $rootFile,string $rootPin,string $contextFile,string $contextPin,string $manager,int $now):array{
        if(!is_dir($distribution)||is_link($distribution)||($d=realpath($distribution))===false)throw new RuntimeException('Missing reviewed distribution.');
        $meta=json_decode(PosUpdateTrust::read($d.'/delivery.json',16384),true,16,JSON_THROW_ON_ERROR);
        $fields=array_keys($meta);sort($fields,SORT_STRING);
        if($fields!==['format','lab_only','publisher_key_sha256','release','runtime_manifest_sha256','sequence']||
           $meta['format']!==1||!is_bool($meta['lab_only'])||($meta['sequence']!==1)||$meta['release']!==$release||
           $meta['runtime_manifest_sha256']!==$runtimePin||$meta['publisher_key_sha256']!==$publisherPin||
           (bool)preg_match('/(?:^|-)lab(?:-|$)/i',$release)!==$meta['lab_only']){
            throw new RuntimeException('Initial distribution identity differs from independent review.');
        }
        $domain=$meta['lab_only']?'beta':'stable';
        self::pin($d.'/runtime/runtime-manifest.json',$runtimePin,20*1024*1024);
        self::pin($d.'/publisher-public.pem',$publisherPin,65536);
        $rootRaw=self::pin($rootFile,$rootPin,1024*1024);
        $contextRaw=self::pin($contextFile,$contextPin,65536);
        $ctx=PosUpdateTrust::decodeCanonical($contextRaw,65536);
        $app=$d.'/application';
        $verified=PosRelease::verify($app.'/release.zip',$app.'/manifest.json',$app.'/manifest.sig',$d.'/publisher-public.pem');
        if(!$verified['verified']||$verified['id']!==$release||$verified['sequence']!==1)throw new RuntimeException('Wrong signed fresh application.');
        $raw=PosUpdateTrust::read($app.'/manifest.json',16*1024*1024);
        $manifest=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        $versions=[];
        foreach(array_keys($manifest['files']) as $path){
            if(!preg_match('#\Aapp/Database/Migrations/.*\.php\z#D',$path))continue;
            if(!preg_match('#\Aapp/Database/Migrations/([0-9]{14}|[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6})_[A-Za-z0-9_]+\.php\z#D',$path,$m))throw new RuntimeException('Unknown packaged migration filename.');
            $versions[]=$m[1];
        }
        $schema=PosApplicationPlan::migrationVersion($versions);
        if(($ctx['schema_version']??null)!==$schema)throw new RuntimeException('Reviewed schema differs from signed application migration inventory.');
        $proof=PosFreshManagerPreflight::verify($rootRaw,$rootPin,$domain,$contextRaw,$contextPin,$manager,$now);
        return ['state'=>'fresh_installer_inputs_verified','domain'=>$domain,'release'=>$release,'application_sequence'=>1,
            'application_manifest_sha256'=>hash('sha256',$raw),'application_archive_sha256'=>$manifest['archive_sha256'],
            'runtime_manifest_sha256'=>$runtimePin,'publisher_key_sha256'=>$publisherPin,'root_sha256'=>$rootPin,
            'context_sha256'=>$contextPin,'expected_schema'=>$schema,'manager'=>$proof,
            'actual_machine_verified'=>false,'installed'=>false,'commercial_approved'=>false];
    }
}
