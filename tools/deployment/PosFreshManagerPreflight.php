<?php

declare(strict_types=1);
require_once __DIR__.'/PosManagerRelease.php';
require_once __DIR__.'/PosApplicationPackage.php';

/**
 * Read-only compatibility check for initial installer assembly. The caller
 * supplies independently reviewed root and initial compatibility-context
 * digests. This is not a substitute for authenticating the Windows installer,
 * verifying the actual machine context, health checks or committing trust.
 */
final class PosFreshManagerPreflight
{
    public static function verify(string $rootRaw,string $anchor,string $domain,string $contextRaw,string $contextPin,string $delivery,int $now):array
    {
        if(!in_array($domain,['beta','stable'],true)||!preg_match('/\A[a-f0-9]{64}\z/D',$contextPin)||!hash_equals($contextPin,hash('sha256',$contextRaw))){
            throw new RuntimeException('Initial compatibility context must match an independent digest.');
        }
        $ctx=PosUpdateTrust::decodeCanonical($contextRaw,65536);
        $keys=array_keys($ctx);sort($keys,SORT_STRING);
        if($keys!==['application_sequence','domain','format','runtime_versions','schema_version']||
           $ctx['format']!==1||$ctx['domain']!==$domain||$ctx['application_sequence']!==1||
           !is_int($ctx['schema_version'])||$ctx['schema_version']<1||!is_array($ctx['runtime_versions'])){
            throw new RuntimeException('Initial compatibility context must identify fresh application generation 1.');
        }
        $state=PosUpdateTrust::bootstrap($rootRaw,$anchor,$domain,$now);
        $b=PosApplicationPackage::bundle($delivery);
        $catalog=PosUpdateTrust::acceptCatalog($rootRaw,$b['catalog'],$state,$now);
        $installed=['domain'=>$domain,'platform'=>'windows','architecture'=>'x64','manager_version'=>'0.0.0',
            'runtime_versions'=>$ctx['runtime_versions'],'schema_version'=>$ctx['schema_version'],
            'sequences'=>['application'=>1,'manager'=>0,'runtime'=>1,'installer'=>1]];
        $authorized=PosUpdateTrust::authorizePackage($rootRaw,$b['catalog'],$b['package'],$catalog['state'],$installed,'manager',$now);
        $p=$authorized['package'];
        if(version_compare($p['version'],'0.0.0','<='))throw new RuntimeException('Initial manager must advance from generation zero.');
        PosUpdateTrust::verifyPayloadFiles($p,$b['archive'],$b['manifest']);
        $m=PosManagerRelease::verifyBound($b['archive'],$b['manifest'],$p);
        return ['state'=>'initial_manager_preflight','domain'=>$domain,'root_sha256'=>$anchor,'context_sha256'=>$contextPin,
            'manager_id'=>$p['release_id'],'manager_version'=>$p['version'],'manager_sequence'=>$p['sequence'],
            'catalog_sha256'=>hash('sha256',$b['catalog']),'package_sha256'=>hash('sha256',$b['package']),
            'manifest_sha256'=>$p['file_manifest_sha256'],'archive_sha256'=>$p['archive_sha256'],
            'archive_bytes'=>$p['archive_bytes'],'files'=>count($m['files']),
            'payload_verified'=>true,'actual_machine_verified'=>false,'installed'=>false,'commercial_approved'=>false];
    }
}
