<?php

declare(strict_types=1);

require_once __DIR__.'/PosPublisherReview.php';
require_once __DIR__.'/PosManagerRelease.php';

/**
 * Publisher/controlled CI input only. Establish an exact prior approved
 * installed manager independently of the candidate being tested. No signing,
 * archive extraction, installation, publication or customer credentials here.
 * The compatibility minimum below is a signature authorization context,
 * NOT a claim that a machine was measured. Native CI must measure actual
 * installed runtime/schema independently before testing the candidate.
 */
final class PosManagerBaseReview
{
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function exact(array $a,array $keys):bool{$x=array_keys($a);sort($x,SORT_STRING);sort($keys,SORT_STRING);return $x===$keys;}
    private static function hex(mixed $s,int $n=64):bool{return is_string($s)&&strlen($s)===$n&&ctype_xdigit($s)&&strtolower($s)===$s;}
    private static function sha(string $raw):string{return hash('sha256',$raw);}
    public static function verify(string $folder,string $root,string $rootPin,string $domain,string $ciRaw,string $ownerRaw,string $reviewPem,string $reviewPin,string $ownerPem,string $ownerPin,string $candidateCommit,string $candidateVersion,int $candidateSequence,int $now):array
    {
        if($reviewPin===$ownerPin||!self::hex($candidateCommit,40)||!preg_match('/\A(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\z/D',$candidateVersion)||$candidateSequence<2||$candidateSequence>2147483647)self::fail('Invalid or non-independent manager baseline request.');
        $bundle=PosApplicationPackage::bundle($folder);
        $state=PosUpdateTrust::bootstrap($root,$rootPin,$domain,$now);
        foreach(PosUpdateTrust::payload($root)['keys'] as $key)if(in_array($key['id'],[$reviewPin,$ownerPin],true))self::fail('Base reviewer, owner and update root/package keys must be independent.');
        $catalog=PosUpdateTrust::acceptCatalog($root,$bundle['catalog'],$state,$now);
        // Untrusted payload only seeds the authorization context; the pinned
        // package and catalog signatures then verify all metadata and binding.
        $hint=PosUpdateTrust::payload($bundle['package']);
        $c=$hint['compatibility']??null;
        if(!is_array($c)||!isset($c['manager_min'],$c['runtime_min'],$c['schema_from_min'],$c['from_sequence_min']))self::fail('Invalid prior manager compatibility metadata.');
        $context=['domain'=>$domain,'platform'=>'windows','architecture'=>'x64','manager_version'=>$c['manager_min'],'runtime_versions'=>$c['runtime_min'],'schema_version'=>$c['schema_from_min'],'sequences'=>['application'=>0,'manager'=>$c['from_sequence_min'],'runtime'=>0,'installer'=>0]];
        $verified=PosUpdateTrust::authorizePackage($root,$bundle['catalog'],$bundle['package'],$catalog['state'],$context,'manager',$now);
        $p=$verified['package'];
        $m=PosManagerRelease::verifyBound($bundle['archive'],$bundle['manifest'],$p);
        if($m['commit']===$candidateCommit||$m['sequence']!==$candidateSequence-1||version_compare($candidateVersion,$m['version'],'<='))self::fail('Candidate must advance the exact previously approved manager, not reuse its source or sequence.');
        // An independent freshly signed baseline adoption is needed even for
        // sequence 1 provisioned by the initial installer. The input must
        // match real prior bytes and documented native installed acceptance,
        // not a lab fixture labeled as production.
        $ci=PosPublisherReview::verify($ciRaw,$reviewPem,$reviewPin,'pos-manager-base-ci');
        $expected=['repository'=>'e-proo/pos','branch'=>'pos/development','source_commit'=>$m['commit'],'version'=>$m['version'],'sequence'=>$m['sequence'],
            'release_id'=>$m['id'],'manifest_sha256'=>$p['file_manifest_sha256'],'archive_sha256'=>$p['archive_sha256'],'root_sha256'=>$rootPin,
            'domain'=>$domain,'envelope_sha256'=>self::sha($bundle['package']),'catalog_sha256'=>self::sha($bundle['catalog']),'approval_sha256'=>$p['approval_sha256']];
        if(!self::exact($ci,array_merge(['format','kind','verified_at','native_run_id','native_job_id','foundation_run_id','native_conclusion','foundation_conclusion','base_origin','bootstrap_sha256','bootstrap_archive_sha256','checks'],array_keys($expected)))||!self::hex($ci['bootstrap_sha256'])||!self::hex($ci['bootstrap_archive_sha256'])||$ci['format']!==1||$ci['base_origin']!=='approved_release'||$ci['native_conclusion']!=='success'||$ci['foundation_conclusion']!=='success'||!is_int($ci['verified_at'])||$ci['verified_at']>$now+60||$ci['verified_at']<$now-172800)self::fail('Exact current independent installed-base acceptance required.');
        foreach($expected as $k=>$v)if($ci[$k]!==$v)self::fail('Base review does not bind approved manager package and catalog.');
        foreach(['native_run_id','native_job_id','foundation_run_id'] as $k)if(!is_int($ci[$k])||$ci[$k]<1)self::fail('Missing native base acceptance reference.');
        $checks=['approved_release_artifact','installed_manifest_and_archive','verified_protected_pointer','actual_native_service_and_http','fixed_bootstrap_verified','not_same_source_fixture'];
        if(!is_array($ci['checks'])||!self::exact($ci['checks'],$checks))self::fail('Incomplete installed-base acceptance checks.');
        foreach($checks as $k)if($ci['checks'][$k]!==true)self::fail('Installed-base acceptance check failed.');
        $owner=PosPublisherReview::verify($ownerRaw,$ownerPem,$ownerPin,'pos-manager-base-owner');
        if(!self::exact($owner,['format','kind','ci_sha256','candidate_commit','candidate_version','candidate_sequence','issued_at','expires_at'])||$owner['format']!==1||$owner['ci_sha256']!==self::sha($ciRaw)||$owner['candidate_commit']!==$candidateCommit||$owner['candidate_version']!==$candidateVersion||$owner['candidate_sequence']!==$candidateSequence||!is_int($owner['issued_at'])||!is_int($owner['expires_at'])||$owner['issued_at']<$ci['verified_at']||$owner['issued_at']>$now+60||$owner['expires_at']<=$now||$owner['expires_at']-$owner['issued_at']>7*86400)self::fail('Owner approval does not bind the exact installed base and candidate request.');
        return ['format'=>1,'state'=>'verified_base_input','base_origin'=>'approved_release','base_commit'=>$m['commit'],'base_version'=>$m['version'],'base_sequence'=>$m['sequence'],'base_manifest_sha256'=>$p['file_manifest_sha256'],'base_archive_sha256'=>$p['archive_sha256'],'base_root_sha256'=>$rootPin,'base_bootstrap_sha256'=>$ci['bootstrap_sha256'],'base_bootstrap_archive_sha256'=>$ci['bootstrap_archive_sha256'],'base_catalog_sha256'=>$expected['catalog_sha256'],'base_envelope_sha256'=>$expected['envelope_sha256'],'base_ci_sha256'=>self::sha($ciRaw),'base_owner_sha256'=>self::sha($ownerRaw),'candidate_commit'=>$candidateCommit,'candidate_version'=>$candidateVersion,'candidate_sequence'=>$candidateSequence,'native_candidate_accepted'=>false];
    }
}
