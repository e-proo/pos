<?php

declare(strict_types=1);

require_once __DIR__ . '/PosRelease.php';
require_once __DIR__ . '/PosUpdateTrustStore.php';

/**
 * Production-shaped, unsigned application build and offline delivery format.
 * Compilation and publisher signing are deliberately separate. No private
 * signing key, installer runtime, installed database, or activation code here.
 */
final class PosApplicationPackage
{
    private const LIMIT = 16 * 1024 * 1024;
    private const BUNDLE = ['catalog.json','manifest.json','package.json','release.zip'];

    private static function fail(string $message): never { throw new RuntimeException($message); }

    private static function jsonFile(string $path): array
    {
        $value=json_decode(PosUpdateTrust::read($path,self::LIMIT),true,64,JSON_THROW_ON_ERROR);
        if(!is_array($value)) self::fail('Invalid build metadata JSON.');
        return $value;
    }

    private static function hash(string $path): string
    {
        $hash=hash_file('sha256',$path);
        if($hash===false) self::fail('Cannot hash build artifact.');
        return $hash;
    }

    private static function write(string $path,string $bytes): void
    {
        $file=fopen($path,'xb');
        if(!$file) self::fail('Cannot create new artifact metadata.');
        try{
            if(fwrite($file,$bytes)!==strlen($bytes)||!fflush($file)||(function_exists('fsync')&&!fsync($file))) self::fail('Cannot persist artifact metadata.');
        } finally { fclose($file); }
    }

    private static function remove(string $folder): void
    {
        if(!is_dir($folder)||is_link($folder)) return;
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $item){if($item->isDir()&&!$item->isLink())rmdir($item->getPathname());else unlink($item->getPathname());}
        rmdir($folder);
    }

    private static function licenses(mixed $value): array
    {
        if(is_string($value))$value=[$value];
        if(!is_array($value))return [];
        return array_values(array_map(static fn(string $name):array=>['license'=>['name'=>$name]],array_filter($value,static fn($v)=>is_string($v)&&trim($v)!=='')));
    }

    /** Inventory from pinned locks; verify actual Composer production set. */
    private static function inventory(string $source,string $version,string $commit): array
    {
        $lock=self::jsonFile($source.'/composer.lock');
        $actual=self::jsonFile($source.'/vendor/composer/installed.json');
        if(($actual['dev']??true)!==false||!is_array($actual['packages']??null)||!is_array($lock['packages']??null)) self::fail('Missing no-dev Composer lock/installation evidence.');
        $locked=[];$installed=[];$components=[];
        foreach($lock['packages'] as $p){
            if(!is_string($p['name']??null)||!is_string($p['version']??null)||isset($locked[$p['name']])) self::fail('Invalid Composer package lock.');
            $locked[$p['name']]=[$p['version'],$p['source']['reference']??$p['dist']['reference']??null];
            $c=['type'=>'library','bom-ref'=>'composer:'.$p['name'],'name'=>$p['name'],'version'=>$p['version'],'properties'=>[['name'=>'pos:scope','value'=>'application-runtime']]];
            if($licenses=self::licenses($p['license']??null))$c['licenses']=$licenses;
            $components[]=$c;
        }
        foreach($actual['packages'] as $p){
            if(!is_string($p['name']??null)||!is_string($p['version']??null)||isset($installed[$p['name']]))self::fail('Invalid installed Composer package.');
            $installed[$p['name']]=[$p['version'],$p['source']['reference']??$p['dist']['reference']??null];
        }
        ksort($installed);ksort($locked);
        if($locked!==$installed||!$locked) self::fail('Installed Composer packages or source references differ from production lock.');
        $npm=self::jsonFile($source.'/package-lock.json');
        if(($npm['lockfileVersion']??null)!==3||!is_array($npm['packages']??null))self::fail('Expected npm lockfile v3.');
        foreach($npm['packages'] as $path=>$p){
            if($path==='')continue;
            if(!is_string($path)||!str_starts_with($path,'node_modules/')||preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)|[\\\\:\x00-\x1f]~',$path)||!is_string($p['version']??null))self::fail('Invalid npm package lock.');
            $name=$p['name']??substr($path,strrpos($path,'node_modules/')+13);
            $c=['type'=>'library','bom-ref'=>'npm:'.$path,'name'=>$name,'version'=>$p['version'],'properties'=>[['name'=>'pos:scope','value'=>($p['dev']??false)?'build-only-lock':'frontend-lock']]];
            if($licenses=self::licenses($p['license']??null)) $c['licenses']=$licenses;
            else{
                // Older npm metadata can omit the license from the lock. Use
                // the installed exact-version package's own declaration and
                // notice, keeping the source and digest in the review SBOM.
                $packageDir=$source.'/'.$path;
                $provided=$packageDir.'/package.json';
                $notice=$packageDir.'/LICENSE';
                if(is_file($provided)&&!is_link($provided)&&is_file($notice)&&!is_link($notice)){
                    $packageJson=self::jsonFile($provided);
                    if(($packageJson['version']??null)!==$p['version'])self::fail('Installed npm package differs from lock: '.$path);
                    $declared=$packageJson['license']??null;
                    if($declared===null&&is_array($packageJson['licenses']??null))$declared=array_values(array_filter(array_column($packageJson['licenses'],'type'),'is_string'));
                    $text=PosUpdateTrust::read($notice,256*1024);
                    if($declared===null&&preg_match('/\A(?:The )?MIT License(?: \(MIT\))?\s/i',$text))$declared='MIT';
                    if($extra=self::licenses($declared)){
                        $c['licenses']=$extra;
                        $c['properties'][]=['name'=>'pos:license-notice-sha256','value'=>hash('sha256',$text)];
                        $c['properties'][]=['name'=>'pos:license-source','value'=>'installed exact-version package declaration/notice; review before publication'];
                    }
                }
            }
            $components[]=$c;
        }
        usort($components,static fn(array $a,array $b):int=>strcmp($a['bom-ref'],$b['bom-ref']));
        return ['bomFormat'=>'CycloneDX','specVersion'=>'1.5','version'=>1,
            'metadata'=>['component'=>['type'=>'application','name'=>'POS','version'=>$version,'bom-ref'=>'pos:'.$commit]],
            'components'=>$components];
    }

    /** Build receipt + SBOM are for publisher review, never automatically approved. */
    public static function build(string $source,string $version,string $commit,int $sequence,string $out,int $epoch): array
    {
        $source=realpath($source)?:self::fail('Missing source.');
        $out=realpath($out)?:self::fail('Missing output.');
        if(!is_dir($out)||$out===$source||str_starts_with($out,$source.DIRECTORY_SEPARATOR))self::fail('Choose an external output directory.');
        $sbom=self::inventory($source,$version,$commit);
        $temp=$out.DIRECTORY_SEPARATOR.'.assemble-'.bin2hex(random_bytes(10));
        if(!mkdir($temp,0700))self::fail('Cannot create assembly workspace.');
        try{
            $p=PosRelease::buildUnsigned($source,$version,$commit,$sequence,$temp,$epoch);
            $dir=dirname($p['archive']);
            $m=PosRelease::inspectUnsignedApplication($p['archive'],$p['manifest']);
            $fonts=array_filter(array_keys($m['files']),static fn(string $path):bool=>str_starts_with($path,'public/resources/theme-fonts/')&&str_ends_with($path,'.woff2'));
            if(count($fonts)<100)self::fail('Compiled offline theme fonts are missing.');
            foreach(['lato','news-cycle','open-sans','raleway','roboto','source-sans-pro','ubuntu'] as $slug){
                if(!isset($m['files']['public/resources/theme-fonts/'.$slug.'/LICENSE.txt'])) self::fail('Missing offline theme font license: '.$slug);
            }
            foreach(['tajawal','ibm-plex','noto-sans','cairo'] as $slug){
                if(!isset($m['files']['public/fonts/pos-print/'.$slug.'-OFL.txt']))self::fail('Missing bundled print font license: '.$slug);
            }
            $sbomBytes=PosUpdateTrust::canonical($sbom);
            self::write($dir.'/sbom.cdx.json',$sbomBytes);
            $unknown=array_values(array_map(static fn(array $x):string=>$x['bom-ref'],array_filter($sbom['components'],static fn(array $c):bool=>!isset($c['licenses']))));
            $receipt=['format'=>1,'kind'=>'application-build','source_commit'=>$commit,'version'=>$version,'sequence'=>$sequence,'source_date_epoch'=>$epoch,
                'archive_bytes'=>$m['archive_bytes'],'archive_sha256'=>$m['archive_sha256'],'file_manifest_sha256'=>self::hash($p['manifest']),
                'composer_lock_sha256'=>self::hash($source.'/composer.lock'),'npm_lock_sha256'=>self::hash($source.'/package-lock.json'),
                'sbom_sha256'=>hash('sha256',$sbomBytes),'files'=>count($m['files']),'offline_theme_fonts'=>count($fonts),
                'php_version'=>PHP_VERSION,'libzip_version'=>ZipArchive::LIBZIP_VERSION,
                'license_review_required'=>$unknown,'secrets_scan'=>'conservative-payload-scan-passed','publisher_approval'=>'required'];
            self::write($dir.'/build-evidence.json',PosUpdateTrust::canonical($receipt));
            $target=$out.DIRECTORY_SEPARATOR.$p['id'];
            if(file_exists($target)||is_link($target)||!rename($dir,$target))self::fail('Build artifact already exists or cannot publish.');
            return ['id'=>$p['id'],'directory'=>$target,'archive_bytes'=>$m['archive_bytes'],'files'=>count($m['files']),'unsigned'=>true,'approval_required'=>true];
        } finally {self::remove($temp);}
    }

    /**
     * Bind the reviewed build to a publisher approval record. No assertion
     * that the record is authentic here: POS-53 controls who may approve.
     * This command only emits unsigned canonical package metadata.
     */
    public static function compose(string $build,string $approvalPath): array
    {
        $approvalRaw=PosUpdateTrust::read($approvalPath,self::LIMIT);
        $a=PosUpdateTrust::decodeCanonical($approvalRaw,self::LIMIT);
        $e=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($build.'/build-evidence.json',self::LIMIT),self::LIMIT);
        $m=PosRelease::inspectUnsignedApplication($build.'/release.zip',$build.'/manifest.json');
        $expected=['format','source_commit','archive_sha256','file_manifest_sha256','build_evidence_sha256','sbom_sha256','domain','root_version','issued_at','expires_at','visibility','notes','compatibility'];
        $keys=array_keys($a);sort($keys);sort($expected);
        if($keys!==$expected||$a['format']!==1||($e['kind']??null)!=='application-build')self::fail('Invalid approval/build record.');
        foreach(['source_commit'=>$m['commit'],'archive_sha256'=>$m['archive_sha256'],'file_manifest_sha256'=>self::hash($build.'/manifest.json'),
                 'build_evidence_sha256'=>self::hash($build.'/build-evidence.json'),'sbom_sha256'=>self::hash($build.'/sbom.cdx.json')] as $key=>$actual){
            if(($a[$key]??null)!==$actual||($key!=='build_evidence_sha256'&&($e[$key]??null)!==$actual))self::fail('Approval does not identify exact reviewed build: '.$key);
        }
        if(($e['version']??null)!==$m['version']||($e['sequence']??null)!==$m['sequence']||($e['archive_bytes']??null)!==$m['archive_bytes'])self::fail('Build identity mismatch.');
        return ['format'=>1,'kind'=>'package','product'=>'pos','package_type'=>'application','domain'=>$a['domain'],'root_version'=>$a['root_version'],
            'issued_at'=>$a['issued_at'],'expires_at'=>$a['expires_at'],'visibility'=>$a['visibility'],'notes'=>$a['notes'],'compatibility'=>$a['compatibility'],
            'release_id'=>$m['id'],'version'=>$m['version'],'source_commit'=>$m['commit'],'sequence'=>$m['sequence'],
            'archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>$a['file_manifest_sha256'],'approval_sha256'=>hash('sha256',$approvalRaw)];
    }

    public static function catalogEntry(string $envelope): array
    {
        $p=PosUpdateTrust::payload($envelope);
        if(($p['kind']??null)!=='package'||($p['package_type']??null)!=='application')self::fail('Expected application envelope.');
        return ['release_id'=>$p['release_id'],'package_type'=>'application','sequence'=>$p['sequence'],'visibility'=>$p['visibility'],
            'envelope_sha256'=>hash('sha256',$envelope),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']];
    }

    /** Transport folder has exactly four immutable files; never executes USB content. */
    public static function bundle(string $directory): array
    {
        if(!is_dir($directory)||is_link($directory)||($root=realpath($directory))===false)self::fail('Missing or unsafe delivery directory.');
        $names=array_values(array_diff(scandir($root)?:[],['.','..']));sort($names,SORT_STRING);
        if($names!==self::BUNDLE)self::fail('Delivery must contain exactly catalog.json, package.json, manifest.json and release.zip.');
        foreach(self::BUNDLE as $name){
            $path=$root.DIRECTORY_SEPARATOR.$name;
            if(!is_file($path)||is_link($path)||realpath($path)!==$path)self::fail('Unsafe delivery file.');
        }
        return ['archive'=>$root.'/release.zip','manifest'=>$root.'/manifest.json',
            'catalog'=>PosUpdateTrust::read($root.'/catalog.json'),'package'=>PosUpdateTrust::read($root.'/package.json')];
    }

    /** Inspect without trusting metadata, before any import; no high-water update. */
    public static function inspect(string $folder): array
    {
        $b=self::bundle($folder);
        $p=PosUpdateTrust::payload($b['package']);
        $m=PosRelease::inspectUnsignedApplication($b['archive'],$b['manifest']);
        return ['id'=>$m['id'],'version'=>$m['version'],'sequence'=>$m['sequence'],'archive_bytes'=>$m['archive_bytes'],
            'archive_sha256'=>$m['archive_sha256'],'files'=>count($m['files']),'claimed_domain'=>$p['domain']??null,'trusted'=>false,'active'=>false];
    }
}
