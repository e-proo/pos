<?php

declare(strict_types=1);

require_once __DIR__ . '/PosUpdateTrust.php';
require_once __DIR__ . '/PosRelease.php';

/**
 * Protected append-only high-water state for the maintenance manager.
 * Installation must create the containing admin/SYSTEM-only directory,
 * reject NTFS reparse points and provide the independently pinned anchor.
 * The journal detects accidental changes/gaps, not a hostile local admin.
 */
final class PosUpdateTrustStore
{
    private const MAX_RECORD = 8 * 1024 * 1024;
    private const MAX_RECORDS = 4096;

    private static function fail(string $reason): never
    {
        throw new RuntimeException($reason);
    }

    private static function directory(string $dir): string
    {
        if (!is_dir($dir) || is_link($dir) || ($real=realpath($dir)) === false) self::fail('Missing or unsafe trust journal directory.');
        return $real;
    }

    private static function name(int $n): string
    {
        return sprintf('record-%08d.json',$n);
    }

    private static function write(string $directory, int $number, ?string $previous, string $rootRaw, array $state): void
    {
        if ($number < 1 || $number > self::MAX_RECORDS) self::fail('Trust journal requires approved compaction.');
        $record=PosUpdateTrust::canonical(['number'=>$number,'previous'=>$previous,'root'=>base64_encode($rootRaw),'state'=>$state]);
        if (strlen($record)>self::MAX_RECORD) self::fail('Trust journal record is oversized.');
        $target=$directory.DIRECTORY_SEPARATOR.self::name($number);
        if (file_exists($target) || is_link($target)) self::fail('Trust journal record already exists.');
        $temp=$directory.DIRECTORY_SEPARATOR.'.pending-'.bin2hex(random_bytes(12));
        $stream=fopen($temp,'xb');
        if ($stream===false) self::fail('Cannot create trust state record.');
        try {
            if (fwrite($stream,$record)!==strlen($record) || !fflush($stream) || (function_exists('fsync') && !fsync($stream))) self::fail('Trust journal write not durable.');
        } finally { fclose($stream); }
        // Pending records are deliberately retained on failure; subsequent
        // operations fail closed rather than silently resetting high-water.
        if (file_exists($target) || is_link($target) || !rename($temp,$target)) self::fail('Cannot publish trust journal record.');
        // Independent protected checkpoint detects a missing tail record. In
        // an interrupted append the old checkpoint and new record differ;
        // fail closed rather than either silently rolling back or accepting.
        $headPath=$directory.DIRECTORY_SEPARATOR.'head.json';
        $headTemp=$directory.DIRECTORY_SEPARATOR.'.head-pending-'.bin2hex(random_bytes(12));
        if (is_link($headPath)) self::fail('Unsafe trust checkpoint path.');
        $headBytes=PosUpdateTrust::canonical(['number'=>$number,'sha256'=>hash('sha256',$record)]);
        $headStream=fopen($headTemp,'xb');
        if ($headStream===false) self::fail('Cannot create trust checkpoint.');
        try {
            if (fwrite($headStream,$headBytes)!==strlen($headBytes)||!fflush($headStream)||(function_exists('fsync')&&!fsync($headStream))) self::fail('Trust checkpoint write failed.');
        } finally { fclose($headStream); }
        if (!rename($headTemp,$headPath)) self::fail('Cannot publish trust checkpoint.');
    }

    public static function initialize(string $directory,string $rootRaw,string $anchor,string $domain,int $now): array
    {
        $state=PosUpdateTrust::bootstrap($rootRaw,$anchor,$domain,$now);
        $parent=dirname($directory);
        if (!is_dir($parent) || is_link($parent) || file_exists($directory) || is_link($directory)) self::fail('Only a new dedicated trust directory can be initialized.');
        if (!mkdir($directory,0700)) self::fail('Cannot create trust journal directory.');
        $lock=fopen($directory.DIRECTORY_SEPARATOR.'.lock','xb');
        if ($lock===false) self::fail('Cannot initialize trust journal lock.');
        try {
            if (!flock($lock,LOCK_EX)) self::fail('Cannot acquire trust journal lock.');
            self::write($directory,1,null,$rootRaw,$state);
            return $state;
        } finally { flock($lock,LOCK_UN);fclose($lock); }
    }

    private static function transition(array $old,array $new,string $oldRoot,string $newRoot): void
    {
        if ($new['domain']!==$old['domain'] || $new['last_seen_utc']<$old['last_seen_utc'] || $new['catalog_version']<$old['catalog_version']) self::fail('Trust journal high-water regression.');
        if ($new['catalog_version']===$old['catalog_version'] && $new['catalog_sha256']!==$old['catalog_sha256']) self::fail('Trust journal redefines a catalog version.');
        foreach($old['observed'] as $type=>$seen){
            $candidate=$new['observed'][$type]??null;
            if (!is_array($candidate) || $candidate['sequence']<$seen['sequence'] || ($candidate['sequence']===$seen['sequence'] && $candidate['sha256']!==$seen['sha256'])) self::fail('Trust journal package high-water regression.');
        }
        if ($new['root_version']===$old['root_version']) {
            if ($newRoot!==$oldRoot || $new['root_sha256']!==$old['root_sha256']) self::fail('Trust journal root silently changed.');
        } else {
            $expected=PosUpdateTrust::rotate($oldRoot,$newRoot,$old,$new['last_seen_utc']);
            if (PosUpdateTrust::canonical($expected)!==PosUpdateTrust::canonical($new)) self::fail('Invalid root rotation record.');
        }
    }

    private static function load(string $directory,string $anchor,int $now): array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D',$anchor)) self::fail('Independently pinned anchor fingerprint required.');
        $entries=scandir($directory);
        if ($entries===false) self::fail('Cannot scan trust journal.');
        $records=[];
        foreach($entries as $entry){
            if ($entry==='.' || $entry==='..' || $entry==='.lock' || $entry==='head.json') continue;
            if (!preg_match('/\Arecord-[0-9]{8}\.json\z/D',$entry)) self::fail('Unexpected or interrupted trust journal record. Recover before updating.');
            $records[]=$entry;
        }
        sort($records,SORT_STRING);
        if (!$records || count($records)>self::MAX_RECORDS) self::fail('Missing or oversized trust journal.');
        $prior=null;$priorRoot=null;$previousHash=null;
        foreach($records as $index=>$file){
            $number=$index+1;
            if ($file!==self::name($number)) self::fail('Trust journal gap.');
            $bytes=PosUpdateTrust::read($directory.DIRECTORY_SEPARATOR.$file,self::MAX_RECORD);
            $record=PosUpdateTrust::decodeCanonical($bytes,self::MAX_RECORD);
            if (array_keys($record)!==['number','previous','root','state'] || $record['number']!==$number || $record['previous']!==$previousHash || !is_string($record['root']) || !is_array($record['state'])) self::fail('Trust journal identity or chain mismatch.');
            $rootRaw=base64_decode($record['root'],true);
            $state=$record['state'];
            if ($rootRaw===false || base64_encode($rootRaw)!==$record['root'] || !is_int($state['last_seen_utc']??null)) self::fail('Invalid trust journal payload.');
            PosUpdateTrust::validateState($state,$state['last_seen_utc']);
            if (!hash_equals($state['root_sha256'],hash('sha256',$rootRaw))) self::fail('Trust journal root digest mismatch.');
            if ($number===1) {
                $initial=PosUpdateTrust::bootstrap($rootRaw,$anchor,$state['domain'],$state['last_seen_utc']);
                if (PosUpdateTrust::canonical($initial)!==PosUpdateTrust::canonical($state)) self::fail('Invalid initial trust journal record.');
            } else {
                self::transition($prior,$state,$priorRoot,$rootRaw);
            }
            $prior=$state;$priorRoot=$rootRaw;$previousHash=hash('sha256',$bytes);
        }
        $head=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($directory.DIRECTORY_SEPARATOR.'head.json',4096),4096);
        if (array_keys($head)!==['number','sha256'] || $head['number']!==count($records) || $head['sha256']!==$previousHash) self::fail('Trust checkpoint mismatch; interrupted or truncated journal.');
        PosUpdateTrust::validateState($prior,$now);
        return ['number'=>count($records),'digest'=>$previousHash,'root'=>$priorRoot,'state'=>$prior];
    }

    /** Serializes metadata changes; no caller may replace the trusted store on replay. */
    private static function operate(string $dir,string $anchor,int $now,callable $operation): array
    {
        $directory=self::directory($dir);
        $path=$directory.DIRECTORY_SEPARATOR.'.lock';
        if (!is_file($path) || is_link($path)) self::fail('Missing or unsafe trust journal lock.');
        $lock=fopen($path,'r+b');
        if ($lock===false) self::fail('Cannot open trust journal lock.');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) self::fail('Trust journal is busy; wait for the current verification.');
            $current=self::load($directory,$anchor,$now);
            $next=$operation($current);
            $newState=$next['state'];
            $newRoot=$next['root']??$current['root'];
            if ($newState!==$current['state'] || $newRoot!==$current['root']) {
                self::transition($current['state'],$newState,$current['root'],$newRoot);
                self::write($directory,$current['number']+1,$current['digest'],$newRoot,$newState);
            }
            // Never return the protected root bytes to CLI logs.
            unset($next['root']);
            return $next;
        } finally { flock($lock,LOCK_UN);fclose($lock); }
    }

    public static function rotate(string $directory,string $anchor,string $newRoot,int $now): array
    {
        return self::operate($directory,$anchor,$now,static function(array $old)use($newRoot,$now):array{
            return ['state'=>PosUpdateTrust::rotate($old['root'],$newRoot,$old['state'],$now),'root'=>$newRoot];
        });
    }

    public static function acceptCatalog(string $directory,string $anchor,string $catalog,int $now): array
    {
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$now):array{
            return PosUpdateTrust::acceptCatalog($old['root'],$catalog,$old['state'],$now);
        });
    }

    public static function status(string $directory,string $anchor,int $now): array
    {
        return self::operate($directory,$anchor,$now,static fn(array $old):array=>['state'=>$old['state']]);
    }

    /**
     * Read-only historical payload observation for an already installed app.
     * Old package expiry does not prevent local recovery. This never advances
     * the observation, authorizes a new package or accepts a different root.
     */
    public static function hasObservedApplication(string $directory,string $anchor,int $sequence,string $digest,int $now): bool
    {
        if ($sequence < 1 || !preg_match('/\A[a-f0-9]{64}\z/D',$digest)) self::fail('Invalid historical application identity.');
        $result=self::operate($directory,$anchor,$now,static function(array $current)use($directory,$sequence,$digest):array{
            for($n=1;$n<=$current['number'];$n++){
                // The whole hash chain and checkpoint were validated under this same lock.
                $record=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($directory.DIRECTORY_SEPARATOR.self::name($n),self::MAX_RECORD),self::MAX_RECORD);
                $seen=$record['state']['observed']['application']??null;
                if(($seen['sequence']??null)===$sequence&&($seen['sha256']??null)===$digest)return ['state'=>$current['state'],'observed'=>true];
            }
            return ['state'=>$current['state'],'observed'=>false];
        });
        return $result['observed'];
    }

    /** Verify the signed application envelope and compatibility without accepting payload bytes. */
    public static function previewApplication(string $directory,string $anchor,string $catalog,string $package,array $installed,int $now): array
    {
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$now):array{
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$old['state'],$installed,'application',$now);
            // A preview is not a verified download. Do not advance the package observation
            // or installed generation until the complete archive and manifest are checked.
            return ['state'=>$old['state'],'package'=>$result['package']];
        });
    }

    /** Authenticate a prospective catalog + exact signed manifest without observing either. */
    public static function previewApplicationManifest(string $directory,string $anchor,string $catalog,string $package,array $installed,string $manifest,int $now): array
    {
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$manifest,$now):array{
            $accepted=PosUpdateTrust::acceptCatalog($old['root'],$catalog,$old['state'],$now);
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$accepted['state'],$installed,'application',$now);
            return ['state'=>$old['state'],'package'=>$result['package']]+PosRelease::boundApplicationSize($manifest,$result['package']);
        });
    }

    /**
     * Read-only archive validation and persist verified package high-water.
     * Stage 47 supports the existing application ZIP format only; other
     * component archive formats must implement their own reviewed validators
     * before stage/apply, not fall back to hash-only extraction.
     */
    public static function verifyApplication(string $directory,string $anchor,string $catalog,string $package,array $installed,string $archive,string $manifest,int $now): array
    {
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$archive,$manifest,$now):array{
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$old['state'],$installed,'application',$now);
            PosUpdateTrust::verifyPayloadFiles($result['package'],$archive,$manifest);
            $verified=PosRelease::verifyBoundApplication($archive,$manifest,$result['package']);
            return ['state'=>$result['state'],'verified'=>$verified,'package'=>$result['package']];
        });
    }

    /**
     * Stage from offline media or an already downloaded bundle. Accept the
     * signed catalog and validate the application atomically under trust lock.
     * Only inactive candidate bytes are written; no installed state is changed.
     * The storage roots are provisioned and ACL-protected by the trusted caller.
     */
    public static function prepareApplication(string $directory,string $anchor,string $catalog,string $package,array $installed,string $archive,string $manifest,?string $staging,int $now): array
    {
        if ($staging !== null) {
            $trust = self::directory($directory);
            $base = self::directory($staging);
            $a = mb_strtolower(str_replace('\\','/',$trust),'UTF-8');
            $b = mb_strtolower(str_replace('\\','/',$base),'UTF-8');
            if ($a === $b || str_starts_with($a,$b.'/') || str_starts_with($b,$a.'/')) self::fail('Trust and candidate storage must be separate.');
            $staging = $base;
        }
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$archive,$manifest,$staging,$now):array{
            $accepted = PosUpdateTrust::acceptCatalog($old['root'],$catalog,$old['state'],$now);
            $result = PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$accepted['state'],$installed,'application',$now);
            PosUpdateTrust::verifyPayloadFiles($result['package'],$archive,$manifest);
            $verified = $staging === null
                ? PosRelease::verifyBoundApplication($archive,$manifest,$result['package'],true)
                : PosRelease::stageBoundApplication($staging,$archive,$manifest,$result['package'],$package);
            return ['state'=>$result['state'],'candidate'=>$verified,'active'=>false];
        });
    }

    /** Re-authorize an inactive candidate against a fresh/current catalog. */
    public static function recheckApplication(string $directory,string $anchor,string $catalog,string $package,array $installed,string $staging,int $now): array
    {
        $base=self::directory($staging);
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$base,$now):array{
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$old['state'],$installed,'application',$now);
            $candidate=$base.DIRECTORY_SEPARATOR.$result['package']['release_id'];
            $verified=PosRelease::verifyBoundCandidate($candidate,$result['package'],$package);
            return ['state'=>$result['state'],'candidate'=>$verified,'active'=>false];
        });
    }

    /** Metadata preview and full download integrity check do not observe or activate
     * the manager package. The fixed bootstrap still reauthorizes it on prepare. */
    public static function previewManager(string $directory,string $anchor,string $catalog,string $package,array $installed,string $manifest,?string $archive,int $now):array
    {
        require_once __DIR__.'/PosManagerRelease.php';
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$manifest,$archive,$now):array{
            $accepted=PosUpdateTrust::acceptCatalog($old['root'],$catalog,$old['state'],$now);
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$accepted['state'],$installed,'manager',$now);
            if(version_compare($result['package']['version'],$installed['manager_version'],'<='))self::fail('Manager version must advance, not merely its sequence.');
            $m=$archive===null?PosManagerRelease::preview($manifest,$result['package']):PosManagerRelease::verifyBound($archive,$manifest,$result['package']);
            return ['state'=>$old['state'],'package'=>$result['package'],'expanded_bytes'=>array_sum(array_column($m['files'],'bytes')),'payload_verified'=>$archive!==null,'active'=>false];
        });
    }

    /** Only the fixed bootstrap authorizes manager payloads. */
    public static function prepareManager(string $directory,string $anchor,string $catalog,string $package,array $installed,string $archive,string $manifest,string $managers,int $now):array
    {
        require_once __DIR__.'/PosManagerRelease.php';
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$archive,$manifest,$managers,$now):array{
            $accepted=PosUpdateTrust::acceptCatalog($old['root'],$catalog,$old['state'],$now);
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$accepted['state'],$installed,'manager',$now);
            if(version_compare($result['package']['version'],$installed['manager_version'],'<='))self::fail('Manager version must advance, not merely its sequence.');
            PosUpdateTrust::verifyPayloadFiles($result['package'],$archive,$manifest);
            $candidate=PosManagerRelease::stage($managers,$archive,$manifest,$package,$result['package']);
            return ['state'=>$result['state'],'candidate'=>$candidate];
        });
    }

    /** Check latest trust again immediately before manager pointer commit. */
    public static function recheckManager(string $directory,string $anchor,string $catalog,string $package,array $installed,string $managers,int $now):array
    {
        require_once __DIR__.'/PosManagerRelease.php';
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$managers,$now):array{
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$old['state'],$installed,'manager',$now);
            if(version_compare($result['package']['version'],$installed['manager_version'],'<='))self::fail('Manager version must advance, not merely its sequence.');
            $p=$result['package'];
            $candidate=PosManagerRelease::verifyTree($managers.DIRECTORY_SEPARATOR.$p['release_id'],$p['file_manifest_sha256'],hash('sha256',$package));
            return ['state'=>$result['state'],'candidate'=>$candidate];
        });
    }


    /** Runtime previews validate the signed target manifest without accepting bytes. */
    public static function previewRuntime(string $directory,string $anchor,string $catalog,string $package,array $installed,string $manifest,int $now):array
    {
        require_once __DIR__.'/PosRuntimePackage.php';
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$manifest,$now):array{
            // Verify a new signed catalog in memory for preview. This lets an
            // offline delivery expose size/compatibility before either the
            // catalog or package high-water is advanced by actual prepare.
            $accepted=PosUpdateTrust::acceptCatalog($old['root'],$catalog,$old['state'],$now);
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$accepted['state'],$installed,'runtime',$now);
            $m=PosRuntimePackage::bound($manifest,$result['package'],$installed);
            return ['state'=>$old['state'],'package'=>$result['package'],'components'=>$m['components'],'expanded_bytes'=>array_sum(array_column($m['files'],'bytes')),'payload_verified'=>false,'active'=>false];
        });
    }

    /** Only complete, role-specific verified runtime staging advances package high-water. */
    public static function prepareRuntime(string $directory,string $anchor,string $catalog,string $package,array $installed,string $archive,string $manifest,string $staging,int $now):array
    {
        require_once __DIR__.'/PosRuntimePackage.php';
        $trust=self::directory($directory);$base=self::directory($staging);
        $a=strtolower(str_replace('\\','/',$trust));$b=strtolower(str_replace('\\','/',$base));
        if($a===$b||str_starts_with($a,$b.'/')||str_starts_with($b,$a.'/'))self::fail('Trust and runtime stage must be separate.');
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$archive,$manifest,$base,$now):array{
            $accepted=PosUpdateTrust::acceptCatalog($old['root'],$catalog,$old['state'],$now);
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$accepted['state'],$installed,'runtime',$now);
            PosUpdateTrust::verifyPayloadFiles($result['package'],$archive,$manifest);
            $raw=PosUpdateTrust::read($manifest,16*1024*1024);
            $candidate=PosRuntimePackage::stage($base,$archive,$raw,$package,$result['package'],$installed);
            return ['state'=>$result['state'],'candidate'=>$candidate,'active'=>false];
        });
    }

    /** Re-authorize the exact inactive runtime before the native transaction. */
    public static function recheckRuntime(string $directory,string $anchor,string $catalog,string $package,array $installed,string $staging,int $now):array
    {
        require_once __DIR__.'/PosRuntimePackage.php';
        $base=self::directory($staging);
        return self::operate($directory,$anchor,$now,static function(array $old)use($catalog,$package,$installed,$base,$now):array{
            $result=PosUpdateTrust::authorizePackage($old['root'],$catalog,$package,$old['state'],$installed,'runtime',$now);
            $p=$result['package'];
            $candidate=PosRuntimePackage::verifyTree($base.DIRECTORY_SEPARATOR.$p['release_id'],$p['file_manifest_sha256'],hash('sha256',$package),$p,$installed);
            return ['state'=>$result['state'],'candidate'=>$candidate,'active'=>false];
        });
    }

}
