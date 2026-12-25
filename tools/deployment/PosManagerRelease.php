<?php

declare(strict_types=1);

/**
 * Distinct, tightly allowlisted manager payload. No app, runtime, bootstrap,
 * publisher tools, keys, state, data or executable binaries. Adding a path
 * requires a reviewed bootstrap update, not an attacker-controlled manifest.
 */
final class PosManagerRelease
{
    public const FILES=[
        'PosApplicationPackage.php','PosApplicationPlan.php','PosCandidateDatabase.php','PosDatabaseSnapshot.php','PosDatabaseLogicalFingerprint.php','PosMariaRuntimeConfiguration.php',
        'PosFullBackup.php','PosLanCertificate.php','PosRelease.php','PosRuntimeControl.php','PosVcRuntimeControl.php','PosRuntimePackage.php','PosRuntimePlan.php','PosUpdateJournal.php','PosUpdateTrust.php',
        'PosUpdateTrustStore.php','PosWindowsConfig.php','PosWindowsLanConfig.php',
        'pos-application-package.php','pos-application-plan.php','pos-backup.php','pos-candidate.php','pos-db-fingerprint.php','pos-maria-runtime-config.php','pos-full-backup.php',
        'pos-lan-cert.php','pos-lan-config.php','pos-lan-probe.php','pos-release.php','pos-runtime-control.php','pos-vc-runtime-control.php','pos-runtime-package.php','pos-update-journal.php','pos-windows-config.php',
        'windows/Disable-PosLanHttps.ps1','windows/Enable-PosLanHttps.ps1','windows/Export-PosRecoveryKey.ps1',
        'windows/Get-PosWindowsStatus.ps1','windows/Invoke-PosFullBackup.ps1','windows/Invoke-PosRelease.ps1',
        'windows/PosLanNative.psm1','windows/PosLanUpdateNative.psm1','windows/PosMaintenanceNative.psm1','windows/PosNative.psm1','windows/PosRuntimeNative.psm1','windows/PosMariaRuntimeNative.psm1','windows/PosVcRuntime.psm1',
        'windows/Prepare-PosLanCertificate.ps1','windows/Register-PosBackupSchedule.ps1','windows/Remove-PosLab.ps1','windows/Test-PosWindows.ps1',
        'windows/Update-PosApplication.ps1','windows/Update-PosWindows.ps1',
    ];
    private const MAX_FILE=4*1024*1024;
    private const MAX_ARCHIVE=32*1024*1024;
    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function manifestJson(array $m):string{return json_encode($m,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";}
    private static function read(string $p,int $limit):string{
        if(!is_file($p)||is_link($p)||($n=filesize($p))===false||$n<1||$n>$limit)self::fail('Missing, unsafe or oversized manager metadata/file.');
        $s=file_get_contents($p);if($s===false||strlen($s)!==$n)self::fail('Cannot read manager material.');return $s;
    }
    private static function sha(string $p):string{return hash_file('sha256',$p)?:self::fail('Cannot hash manager file.');}
    private static function identity(string $version,string $commit,int $seq):string{
        if(!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/D',$version)||strlen($version)>24||!preg_match('/\A[a-f0-9]{40}\z/D',$commit)||$seq<1||$seq>2147483647)self::fail('Invalid manager identity.');
        return $version.'-'.$commit;
    }
    private static function remove(string $p):void{
        if(!is_dir($p)||is_link($p))return;
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($p);
    }
    private static function names():array{$a=self::FILES;sort($a,SORT_STRING);return $a;}
    public static function build(string $source,string $version,string $commit,int $seq,string $output,int $epoch):array{
        $id=self::identity($version,$commit,$seq);
        if($epoch<315532800||$epoch>2147483647)self::fail('Invalid manager epoch.');
        $src=realpath($source)?:self::fail('Manager source not found.');$out=realpath($output)?:self::fail('Output missing.');
        if($out===$src||str_starts_with($out,$src.DIRECTORY_SEPARATOR))self::fail('Manager output must be external.');
        $target=$out.DIRECTORY_SEPARATOR.$id;$tmp=$out.DIRECTORY_SEPARATOR.'.manager-build-'.bin2hex(random_bytes(10));
        if(file_exists($target)||is_link($target)||!mkdir($tmp,0700))self::fail('Manager release output cannot be overwritten.');
        $z=new ZipArchive();$open=false;
        try{
            if($z->open($tmp.'/release.zip',ZipArchive::CREATE|ZipArchive::EXCL)!==true)self::fail('Cannot build manager archive.');$open=true;$files=[];
            foreach(self::names() as $name){
                $path=$src.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$name);$real=realpath($path);
                if($real!==$path)self::fail('Unsafe manager source entry.');
                $bytes=self::read($path,self::MAX_FILE);
                // No PEM private material or credential-token literals in this payload.
                // Existing trust verifier text deliberately names private PEM markers;
                // scan only actual base64 PEM blocks rather than explanatory constants.
                if(preg_match('/-----BEGIN (?:[A-Z0-9 ]+ )?PRIVATE KEY-----\s+[A-Za-z0-9+\/=]{48,}/',$bytes))self::fail('Private PEM material forbidden in manager.');
                $files[$name]=['bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
                if(!$z->addFromString($name,$bytes)||!$z->setMtimeName($name,$epoch)||!$z->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100644<<16)||!$z->setCompressionName($name,ZipArchive::CM_DEFLATE,6))self::fail('Cannot add manager entry.');
            }
            if(!$z->close())self::fail('Cannot finalize manager archive.');$open=false;
            $manifest=['format'=>1,'kind'=>'manager','id'=>$id,'version'=>$version,'commit'=>$commit,'sequence'=>$seq,'archive_bytes'=>filesize($tmp.'/release.zip'),'archive_sha256'=>self::sha($tmp.'/release.zip'),'files'=>$files];
            $raw=self::manifestJson($manifest);if(file_put_contents($tmp.'/manifest.json',$raw)!==strlen($raw))self::fail('Cannot persist manager manifest.');
            self::check($tmp.'/release.zip',$manifest,null);
            if(file_exists($target)||!rename($tmp,$target))self::fail('Cannot publish manager build.');
            return ['directory'=>$target,'id'=>$id,'archive_bytes'=>$manifest['archive_bytes'],'archive_sha256'=>$manifest['archive_sha256'],'manifest_sha256'=>hash('sha256',$raw),'files'=>count($files),'unsigned'=>true];
        }finally{if($open)$z->close();self::remove($tmp);}
    }
    private static function decode(string $raw):array{
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($m)||self::manifestJson($m)!==$raw||($m['format']??null)!==1||($m['kind']??null)!=='manager'||!is_int($m['sequence']??null)||$m['id']!==self::identity($m['version'],$m['commit'],$m['sequence'])||!is_int($m['archive_bytes']??null)||$m['archive_bytes']<1||$m['archive_bytes']>self::MAX_ARCHIVE||!preg_match('/\A[a-f0-9]{64}\z/D',$m['archive_sha256']??'')||!is_array($m['files']??null)||array_keys($m['files'])!==self::names())self::fail('Invalid manager manifest or non-allowlisted file inventory.');
        foreach($m['files'] as $e){if(!is_int($e['bytes']??null)||$e['bytes']<1||$e['bytes']>self::MAX_FILE||!preg_match('/\A[a-f0-9]{64}\z/D',$e['sha256']??''))self::fail('Invalid manager file bounds.');}
        return $m;
    }
    private static function bound(string $manifest,array $p):array{
        $raw=self::read($manifest,1024*1024);$m=self::decode($raw);
        if(($p['package_type']??null)!=='manager'||($p['file_manifest_sha256']??null)!==hash('sha256',$raw)||$p['release_id']!==$m['id']||$p['source_commit']!==$m['commit']||$p['version']!==$m['version']||$p['sequence']!==$m['sequence']||$p['archive_sha256']!==$m['archive_sha256']||$p['archive_bytes']!==$m['archive_bytes'])self::fail('Manager manifest not authorized by signed envelope.');
        return $m;
    }
    /** Signed manifest-only review, without staging or executing candidate code. */
    public static function preview(string $manifest,array $authorized):array {
        return self::bound($manifest,$authorized);
    }
    /** Verify exact complete manager payload, without staging or activation. */
    public static function verifyBound(string $archive,string $manifest,array $authorized):array {
        $m=self::bound($manifest,$authorized);
        self::check($archive,$m,null);
        return $m;
    }
    private static function check(string $archive,array $m,?string $dest):void{
        clearstatcache(true,$archive);
        if(!is_file($archive)||is_link($archive)||filesize($archive)!==$m['archive_bytes']||self::sha($archive)!==$m['archive_sha256'])self::fail('Manager archive differs from manifest.');
        $z=new ZipArchive();if($z->open($archive,ZipArchive::RDONLY)!==true)self::fail('Invalid manager ZIP.');
        try{
            if($z->numFiles!==count($m['files']))self::fail('Unexpected manager ZIP entry count.');
            $seen=[];
            for($i=0;$i<$z->numFiles;$i++){
                $s=$z->statIndex($i);$name=$s['name']??'';
                if(isset($seen[$name])||!isset($m['files'][$name])||$s['size']!==$m['files'][$name]['bytes']||!empty($s['encryption_method']))self::fail('Invalid manager ZIP entry.');
                if(!$z->getExternalAttributesIndex($i,$os,$flags)||($os===ZipArchive::OPSYS_UNIX&&(($flags>>16)&0170000)!==0100000))self::fail('Non-regular manager ZIP entry.');
                $data=$z->getFromIndex($i,self::MAX_FILE+1);
                if(!is_string($data)||strlen($data)!==$m['files'][$name]['bytes']||hash('sha256',$data)!==$m['files'][$name]['sha256'])self::fail('Manager entry checksum mismatch.');
                if($dest!==null){
                    $path=$dest.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$name);
                    if(!is_dir(dirname($path))&&!mkdir(dirname($path),0700,true))self::fail('Cannot stage manager folder.');
                    $file=fopen($path,'xb');if(!$file)self::fail('Cannot stage manager entry.');try{if(fwrite($file,$data)!==strlen($data))self::fail('Cannot write manager file.');}finally{fclose($file);}
                }
                $seen[$name]=true;
            }
        }finally{$z->close();}
    }
    public static function inspect(string $archive,string $manifest):array{$m=self::decode(self::read($manifest,1024*1024));self::check($archive,$m,null);return $m;}
    public static function stage(string $base,string $archive,string $manifest,string $envelope,array $authorized):array{
        $m=self::bound($manifest,$authorized);$root=realpath($base)?:self::fail('Protected manager directory missing.');
        if(is_link($base)||!is_dir($root))self::fail('Unsafe manager staging directory.');
        $target=$root.DIRECTORY_SEPARATOR.$m['id'];
        if(is_dir($target)&&!is_link($target))return self::verifyTree($target,hash('sha256',self::read($manifest,1024*1024)),hash('sha256',$envelope));
        if(file_exists($target)||is_link($target))self::fail('Unsafe or existing manager candidate.');
        $tmp=$root.DIRECTORY_SEPARATOR.'.manager-stage-'.bin2hex(random_bytes(8));
        if(!mkdir($tmp,0700))self::fail('Cannot create manager stage.');
        try{
            self::check($archive,$m,$tmp);
            $raw=self::read($manifest,1024*1024);
            if(file_put_contents($tmp.'/.manager-manifest.json',$raw)!==strlen($raw)||file_put_contents($tmp.'/.manager-package.json',$envelope)!==strlen($envelope))self::fail('Cannot persist manager evidence.');
            self::verifyTree($tmp,hash('sha256',$raw),hash('sha256',$envelope));
            if(file_exists($target)||!rename($tmp,$target))self::fail('Cannot publish complete inactive manager.');
            return ['id'=>$m['id'],'version'=>$m['version'],'sequence'=>$m['sequence'],'path'=>$target,'manifest_sha256'=>hash('sha256',$raw),'package_sha256'=>hash('sha256',$envelope),'active'=>false];
        }finally{self::remove($tmp);}
    }
    /** Committed pointer pins exact bytes: already-installed offline manager
     * remains usable for backup/recovery even after catalog expiry. */
    public static function verifyTree(string $directory,string $manifestSha,string $packageSha):array{
        $root=realpath($directory)?:self::fail('Manager generation missing.');
        if(is_link($directory)||!is_dir($root))self::fail('Unsafe manager generation.');
        $raw=self::read($root.'/.manager-manifest.json',1024*1024);$envelope=self::read($root.'/.manager-package.json',4*1024*1024);
        if(hash('sha256',$raw)!==$manifestSha||hash('sha256',$envelope)!==$packageSha)self::fail('Manager pointer digest mismatch.');
        $m=self::decode($raw);$found=[];
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
        foreach($it as $e){
            $path=str_replace(DIRECTORY_SEPARATOR,'/',substr($e->getPathname(),strlen($root)+1));
            if($e->isLink()||realpath($e->getPathname())!==$e->getPathname())self::fail('Unexpected link in manager generation.');
            if($e->isDir()){if($path!=='windows')self::fail('Unexpected manager directory.');continue;}
            if(in_array($path,['.manager-manifest.json','.manager-package.json'],true))continue;
            if(!isset($m['files'][$path])||!$e->isFile()||filesize($e->getPathname())!==$m['files'][$path]['bytes']||self::sha($e->getPathname())!==$m['files'][$path]['sha256'])self::fail('Manager file integrity mismatch.');
            $found[$path]=true;
        }
        if(count($found)!==count($m['files']))self::fail('Missing manager file.');
        return ['id'=>$m['id'],'version'=>$m['version'],'sequence'=>$m['sequence'],'path'=>$root,'manifest_sha256'=>$manifestSha,'package_sha256'=>$packageSha,'active'=>false];
    }
}
