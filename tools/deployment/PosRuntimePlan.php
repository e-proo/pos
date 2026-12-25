<?php

declare(strict_types=1);

require_once __DIR__.'/PosApplicationPlan.php';
require_once __DIR__.'/PosRuntimePackage.php';

/** Runtime prepare/recheck only. The native journal and service switch are separate. */
final class PosRuntimePlan
{
    private static function local(string $installation,int $schema,array $measured):array{
        $x=PosApplicationPlan::local($installation,$schema);
        // Read the actual versions in the protected native caller. Never accept
        // a version claimed by the envelope as the installed runtime.
        if(PosUpdateTrust::canonical($measured)!==PosUpdateTrust::canonical($x['context']['runtime_versions']))throw new RuntimeException('Measured runtime differs from committed compatibility context.');
        $stage=$x['root'].DIRECTORY_SEPARATOR.'control'.DIRECTORY_SEPARATOR.'runtime-candidates';
        if(!is_dir($stage)||is_link($stage)||realpath($stage)!==$stage)throw new RuntimeException('Protected runtime candidate directory not provisioned.');
        return $x+['runtime_stage'=>$stage];
    }
    public static function prepare(string $installation,string $delivery,int $schema,array $measured,int $now):array{
        $x=self::local($installation,$schema,$measured);
        $b=PosApplicationPackage::bundle($delivery);
        $r=PosUpdateTrustStore::prepareRuntime($x['trust'],$x['anchor'],$b['catalog'],$b['package'],$x['context'],$b['archive'],$b['manifest'],$x['runtime_stage'],$now);
        return ['state'=>'verified_runtime_candidate','candidate'=>$r['candidate'],'active'=>false];
    }
    public static function recheck(string $installation,string $catalog,string $package,int $schema,array $measured,int $now):array{
        $x=self::local($installation,$schema,$measured);
        $r=PosUpdateTrustStore::recheckRuntime($x['trust'],$x['anchor'],PosUpdateTrust::read($catalog),PosUpdateTrust::read($package),$x['context'],$x['runtime_stage'],$now);
        return ['state'=>'verified_runtime_candidate','candidate'=>$r['candidate'],'active'=>false];
    }
    public static function preview(string $installation,string $catalog,string $package,string $manifest,int $schema,array $measured,int $now):array{
        $x=self::local($installation,$schema,$measured);
        $r=PosUpdateTrustStore::previewRuntime($x['trust'],$x['anchor'],PosUpdateTrust::read($catalog),PosUpdateTrust::read($package),$x['context'],PosUpdateTrust::read($manifest,16*1024*1024),$now);
        return ['state'=>'runtime_offer','id'=>$r['package']['release_id'],'sequence'=>$r['package']['sequence'],'version'=>$r['package']['version'],'notes'=>$r['package']['notes'],'archive_bytes'=>$r['package']['archive_bytes'],'expanded_bytes'=>$r['expanded_bytes'],'components'=>$r['components'],'payload_verified'=>false,'active'=>false];
    }
}
