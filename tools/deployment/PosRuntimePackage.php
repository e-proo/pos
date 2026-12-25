<?php

declare(strict_types=1);

require_once __DIR__.'/PosUpdateTrust.php';

/**
 * Independently reviewed Windows runtime payload. This class only builds,
 * verifies and stages immutable component bytes: it never starts binaries,
 * replaces a service, changes the trust pointer or touches business data.
 */
final class PosRuntimePackage
{
    private const COMPONENTS=['apache','mariadb','php','vc'];
    private const REQUIRED=[
        'apache'=>['apache/bin/httpd.exe','apache/conf/mime.types','apache/modules/mod_ssl.so'],
        'php'=>['php/php.exe','php/php8ts.dll','php/php8apache2_4.dll','php/ext/php_mysqli.dll','php/ext/php_intl.dll','php/ext/php_openssl.dll','php/ext/php_mbstring.dll','php/ext/php_zip.dll'],
        'mariadb'=>['mariadb/bin/mariadbd.exe','mariadb/bin/mariadb.exe','mariadb/bin/mariadb-admin.exe','mariadb/bin/mariadb-install-db.exe','mariadb/bin/mariadb-dump.exe','mariadb/bin/mariadb-upgrade.exe'],
        'vc'=>['prerequisites/vc-redist.json','prerequisites/vc_redist.x64.exe'],
    ];
    private const MAX_ARCHIVE=1073741824;
    private const MAX_TOTAL=4294967296;
    private const MAX_FILE=536870912;
    private const MAX_MANIFEST=16777216;

    private static function fail(string $why):never{throw new RuntimeException($why);}
    private static function hash(string $p):string{return hash_file('sha256',$p)?:self::fail('Cannot hash runtime material.');}
    private static function digest(mixed $v):bool{return is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/D',$v)===1;}
    private static function identity(string $version,string $commit,int $seq):string{
        if(!preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}\z/D',$version)||strlen($version)>30||!preg_match('/\A[a-f0-9]{40}\z/D',$commit)||$seq<2||$seq>2147483647)self::fail('Invalid runtime package identity.');
        return $version.'-'.$commit;
    }
    private static function exact(array $a,array $keys):bool{$actual=array_keys($a);sort($actual,SORT_STRING);sort($keys,SORT_STRING);return $actual===$keys;}
    private static function component(string $path):string{
        if(strlen($path)>220||!preg_match('/\A[\x20-\x7e]+\z/D',$path)||preg_match('/[\\\\<>:"|?*]/',$path))self::fail('Unsafe runtime path.');
        $parts=explode('/',$path);
        foreach($parts as $part){
            if($part===''||$part==='.'||$part==='..'||preg_match('/[ .]\z/D',$part)||preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/iD',$part))self::fail('Unsafe Windows runtime filename.');
        }
        if(count($parts)<2)self::fail('Runtime file outside selected component.');
        $prefix=$parts[0];
        if($prefix==='prerequisites'){
            if(!in_array($path,self::REQUIRED['vc'],true))self::fail('Unknown shared prerequisite file.');
            return 'vc';
        }
        if(!in_array($prefix,['apache','mariadb','php'],true))self::fail('Runtime component not allowlisted.');
        // These directories belong to the local installation, not a vendor payload.
        if(in_array(strtolower($parts[1]),['data','logs','writable','backups','control','trust','config','uploads','sessions'],true))self::fail('Mutable or sensitive data forbidden in runtime package.');
        if(preg_match('/(?:^|\/)(?:\.env|.*\.(?:pem|key|pfx|p12))\z/iD',$path))self::fail('Potential private credential file forbidden in runtime package.');
        return $prefix;
    }
    private static function version(mixed $v,string $component):string{
        if(!is_string($v)||strlen($v)>40||!preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2,3}\z/D',$v))self::fail('Invalid runtime component version.');
        $parts=explode('.',$v);$family=implode('.',array_slice($parts,0,2));
        if(($component==='vc'&&(count($parts)!==4||$parts[0]!=='14'))||($component!=='vc'&&count($parts)!==3)||($component==='apache'&&$family!=='2.4')||($component==='php'&&$family!=='8.4')||($component==='mariadb'&&$family!=='11.8'))self::fail('Runtime family not approved for automatic native update.');
        return $v;
    }
    private static function url(mixed $url,string $component,bool $license=false):void{
        if(!is_string($url)||strlen($url)>512||!filter_var($url,FILTER_VALIDATE_URL))self::fail('Invalid vendor review reference.');
        $p=parse_url($url);$host=strtolower($p['host']??'');
        $hosts=match($component){'apache'=>['httpd.apache.org','www.apachelounge.com','www.apache.org'],'php'=>['php.net','www.php.net','windows.php.net','downloads.php.net'],'mariadb'=>['mariadb.org','archive.mariadb.org','mariadb.com','www.mariadb.com'],'vc'=>['aka.ms','learn.microsoft.com','download.visualstudio.microsoft.com']};
        if(($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['port'])||!in_array($host,$hosts,true)||isset($p['fragment']))self::fail($license?'Unapproved license reference.':'Unapproved vendor source reference.');
    }
    private static function components(array $components):array{
        $keys=array_keys($components);sort($keys,SORT_STRING);
        if(!$keys||array_diff($keys,self::COMPONENTS)||count($keys)>2||(count($keys)>1&&$keys!==['apache','php']))self::fail('Only one independent component or an Apache/PHP compatibility pair is allowed.');
        foreach($components as $name=>$review){
            if(!is_array($review)||!self::exact($review,['from','to','vendor_source','vendor_sha256','license']))self::fail('Incomplete runtime review metadata.');
            $from=self::version($review['from'],$name);$to=self::version($review['to'],$name);
            if(!version_compare($to,$from,'>')||!self::digest($review['vendor_sha256']))self::fail('Runtime downgrade/no-change or missing vendor archive pin.');
            self::url($review['vendor_source'],$name);self::url($review['license'],$name,true);
        }
        ksort($components,SORT_STRING);return $components;
    }
    private static function records(array $files,array $components,bool $subset):array{
        if(!$files||count($files)>40000||!array_is_list($files))self::fail('Invalid runtime inventory.');
        $out=[];$case=[];$dirs=[];$total=0;
        foreach($files as $f){
            if(!is_array($f)||!self::exact($f,['path','bytes','sha256'])||!is_string($f['path'])||!is_int($f['bytes'])||$f['bytes']<0||$f['bytes']>self::MAX_FILE||!self::digest($f['sha256']))self::fail('Invalid runtime inventory entry.');
            $path=$f['path'];
            if($subset){$prefix=explode('/',$path,2)[0];$selected=$prefix==='prerequisites'?'vc':$prefix;if(!isset($components[$selected]))continue;}
            $component=self::component($path);$key=strtolower($path);
            if(isset($case[$key])||isset($dirs[$key]))self::fail('Duplicate/colliding runtime entries.');
            $case[$key]=true;$parts=explode('/',$path);array_pop($parts);
            while($parts){$realParent=implode('/',$parts);$parent=strtolower($realParent);if(isset($case[$parent])||(isset($dirs[$parent])&&$dirs[$parent]!==$realParent))self::fail('Runtime file/directory or case collision.');$dirs[$parent]=$realParent;array_pop($parts);}
            if(!isset($components[$component])){if(!$subset)self::fail('Unexpected unselected runtime component.');continue;}
            $total+=$f['bytes'];if($total>self::MAX_TOTAL)self::fail('Runtime expanded size too large.');
            $out[$path]=$f;
        }
        foreach($components as $component=>$_){
            foreach(self::REQUIRED[$component] as $required)if(!isset($out[$required])||$out[$required]['bytes']<1)self::fail('Selected runtime is missing required files.');
            if($component==='vc'){
                if(!hash_equals($components['vc']['vendor_sha256'],$out['prerequisites/vc_redist.x64.exe']['sha256']))self::fail('VC redistributable differs from reviewed publisher pin.');
            }else{
                $license=false;
                foreach(array_keys($out) as $path){if(str_starts_with($path,$component.'/')&&preg_match('/(?:^|\/)(?:license|licence|copying|notice)(?:[._ -]|\z)/iD',basename($path))){$license=true;break;}}
                if(!$license)self::fail('Vendor license/notices missing from runtime component.');
            }
        }
        ksort($out,SORT_STRING);return $out;
    }
    private static function write(string $path,string $raw):void{
        $f=fopen($path,'xb');if(!$f)self::fail('Cannot create runtime evidence.');
        try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||(function_exists('fsync')&&!fsync($f)))self::fail('Cannot persist runtime evidence.');}finally{fclose($f);}
    }
    private static function remove(string $p):void{
        if(!is_dir($p)||is_link($p))return;
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $e){if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($p);
    }
    private static function root(string $p):string{
        if(!is_dir($p)||is_link($p)||($real=realpath($p))===false)self::fail('Missing or unsafe runtime directory.');
        return $real;
    }
    /** Build only selected components from a separately reviewed, pinned vendor-tree manifest. */
    public static function build(string $source,string $sourceManifestSha,array $review,string $version,string $commit,int $seq,string $output,int $epoch):array{
        $id=self::identity($version,$commit,$seq);
        if($epoch<315532800||$epoch>2147483647||!self::digest($sourceManifestSha))self::fail('Invalid runtime build epoch or independent vendor-tree pin.');
        $components=self::components($review);$src=self::root($source);$out=self::root($output);
        if(strtolower($out)===strtolower($src)||str_starts_with(strtolower($out),strtolower($src.DIRECTORY_SEPARATOR))||str_starts_with(strtolower($src),strtolower($out.DIRECTORY_SEPARATOR)))self::fail('Runtime source and output must be separate.');
        $raw=PosUpdateTrust::read($src.'/runtime-manifest.json',self::MAX_MANIFEST);
        if(!hash_equals($sourceManifestSha,hash('sha256',$raw)))self::fail('Vendor-tree manifest does not match independent pin.');
        $sourceMeta=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($sourceMeta)||!self::exact($sourceMeta,['format','files'])||$sourceMeta['format']!==1||!is_array($sourceMeta['files']))self::fail('Invalid source runtime manifest.');
        $files=self::records($sourceMeta['files'],$components,true);
        // Validate every actual file in selected components, including extra files,
        // instead of silently packaging a subset of a modified distribution.
        $actual=[];
        foreach($components as $c=>$_){
            $folder=$src.DIRECTORY_SEPARATOR.($c==='vc'?'prerequisites':$c);
            if(realpath($folder)!==$folder||is_link($folder)||!is_dir($folder))self::fail('Unsafe vendor component root.');
            $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
            foreach($it as $e){
                $p=$e->getPathname();if($e->isLink()||realpath($p)!==$p)self::fail('Unsafe vendor component entry.');
                if($e->isDir())continue;
                $name=str_replace(DIRECTORY_SEPARATOR,'/',substr($p,strlen($src)+1));
                if(!isset($files[$name])||!$e->isFile()||$e->getSize()!==$files[$name]['bytes']||!hash_equals($files[$name]['sha256'],self::hash($p)))self::fail('Unlisted or changed vendor-tree file.');
                $actual[$name]=$p;
            }
        }
        if(count($actual)!==count($files))self::fail('Missing vendor-tree file.');
        $target=$out.DIRECTORY_SEPARATOR.$id;$tmp=$out.DIRECTORY_SEPARATOR.'.runtime-build-'.bin2hex(random_bytes(12));
        if(file_exists($target)||is_link($target)||!mkdir($tmp,0700))self::fail('Runtime build must be new.');
        $z=new ZipArchive();$open=false;
        try{
            if($z->open($tmp.'/release.zip',ZipArchive::CREATE|ZipArchive::EXCL)!==true)self::fail('Cannot create runtime ZIP.');$open=true;
            foreach($files as $name=>$f){
                if(!$z->addFile($actual[$name],$name)||!$z->setMtimeName($name,$epoch)||!$z->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100644<<16)||!$z->setCompressionName($name,ZipArchive::CM_DEFLATE,6))self::fail('Cannot add reviewed runtime file.');
            }
            if(!$z->close())self::fail('Cannot finalize runtime ZIP.');$open=false;
            $manifest=['format'=>1,'kind'=>'runtime','id'=>$id,'version'=>$version,'commit'=>$commit,'sequence'=>$seq,'platform'=>'windows','architecture'=>'x64','source_manifest_sha256'=>$sourceManifestSha,'components'=>$components,'archive_bytes'=>filesize($tmp.'/release.zip'),'archive_sha256'=>self::hash($tmp.'/release.zip'),'files'=>array_values($files)];
            $manifestRaw=PosUpdateTrust::canonical($manifest);self::write($tmp.'/manifest.json',$manifestRaw);
            self::inspect($tmp.'/release.zip',$tmp.'/manifest.json');
            if(file_exists($target)||!rename($tmp,$target))self::fail('Cannot publish unsigned runtime build.');
            return ['directory'=>$target,'id'=>$id,'sequence'=>$seq,'archive_bytes'=>$manifest['archive_bytes'],'archive_sha256'=>$manifest['archive_sha256'],'manifest_sha256'=>hash('sha256',$manifestRaw),'components'=>$components,'unsigned'=>true];
        }finally{if($open)$z->close();self::remove($tmp);}
    }
    private static function decode(string $raw):array{
        $m=PosUpdateTrust::decodeCanonical($raw,self::MAX_MANIFEST);
        if(!self::exact($m,['format','kind','id','version','commit','sequence','platform','architecture','source_manifest_sha256','components','archive_bytes','archive_sha256','files'])||$m['format']!==1||$m['kind']!=='runtime'||$m['platform']!=='windows'||$m['architecture']!=='x64'||!is_int($m['sequence'])||$m['id']!==self::identity($m['version'],$m['commit'],$m['sequence'])||!self::digest($m['source_manifest_sha256'])||!self::digest($m['archive_sha256'])||!is_int($m['archive_bytes'])||$m['archive_bytes']<1||$m['archive_bytes']>self::MAX_ARCHIVE||!is_array($m['components'])||!is_array($m['files']))self::fail('Invalid runtime manifest.');
        $components=self::components($m['components']);$records=self::records($m['files'],$components,false);
        if(array_values($records)!==$m['files'])self::fail('Runtime file inventory is not sorted deterministically.');
        return $m;
    }
    private static function check(string $archive,array $m,?string $dest):void{
        clearstatcache(true,$archive);
        if(!is_file($archive)||is_link($archive)||filesize($archive)!==$m['archive_bytes']||!hash_equals($m['archive_sha256'],self::hash($archive)))self::fail('Runtime archive identity mismatch.');
        $files=self::records($m['files'],$m['components'],false);
        $z=new ZipArchive();if($z->open($archive,ZipArchive::RDONLY)!==true)self::fail('Invalid runtime ZIP.');
        try{
            if($z->numFiles!==count($files))self::fail('Unexpected runtime ZIP entry count.');
            $seen=[];
            for($i=0;$i<$z->numFiles;$i++){
                $entry=$z->statIndex($i);$name=$entry['name']??'';
                if(isset($seen[$name])||!isset($files[$name])||$entry['size']!==$files[$name]['bytes']||!empty($entry['encryption_method']))self::fail('Unexpected runtime ZIP entry.');
                if(!$z->getExternalAttributesIndex($i,$os,$flags)||$os!==ZipArchive::OPSYS_UNIX||(($flags>>16)&0170000)!==0100000)self::fail('Non-regular runtime ZIP entry.');
                $in=$z->getStreamIndex($i);if(!$in)self::fail('Cannot read runtime ZIP entry.');
                $out=null;
                try{
                    if($dest!==null){$path=$dest.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$name);if(!is_dir(dirname($path))&&!mkdir(dirname($path),0700,true))self::fail('Cannot stage runtime directory.');$out=fopen($path,'xb');if(!$out)self::fail('Cannot stage runtime file.');}
                    $hash=hash_init('sha256');$size=0;
                    while(!feof($in)){$chunk=fread($in,1048576);if($chunk===false)self::fail('Runtime ZIP read error.');if($chunk===''){if(!feof($in))self::fail('Runtime ZIP stalled.');break;}$size+=strlen($chunk);if($size>$files[$name]['bytes'])self::fail('Runtime ZIP expanded beyond signed bounds.');hash_update($hash,$chunk);if($out&&fwrite($out,$chunk)!==strlen($chunk))self::fail('Runtime stage write error.');}
                    if($size!==$files[$name]['bytes']||!hash_equals($files[$name]['sha256'],hash_final($hash)))self::fail('Runtime ZIP file digest mismatch.');
                    if($out&&(!fflush($out)||(function_exists('fsync')&&!fsync($out))))self::fail('Runtime stage not durable.');
                }finally{fclose($in);if($out)fclose($out);}
                $seen[$name]=true;
            }
        }finally{$z->close();}
    }
    public static function inspect(string $archive,string $manifest):array{
        $m=self::decode(PosUpdateTrust::read($manifest,self::MAX_MANIFEST));self::check($archive,$m,null);return $m;
    }
    /** Metadata must be bound to the authorized runtime envelope and exact installed base. */
    public static function bound(string $raw,array $authorized,array $installed):array{
        $m=self::decode($raw);
        if(($authorized['package_type']??null)!=='runtime'||($authorized['file_manifest_sha256']??null)!==hash('sha256',$raw)||$authorized['release_id']!==$m['id']||$authorized['version']!==$m['version']||$authorized['source_commit']!==$m['commit']||$authorized['sequence']!==$m['sequence']||$authorized['archive_sha256']!==$m['archive_sha256']||$authorized['archive_bytes']!==$m['archive_bytes'])self::fail('Runtime manifest not bound to signed envelope.');
        foreach($m['components'] as $name=>$c)if(($installed['runtime_versions'][$name]??null)!==$c['from'])self::fail('Runtime component base differs from installed version.');
        return $m;
    }
    public static function stage(string $base,string $archive,string $raw,string $envelope,array $authorized,array $installed):array{
        $m=self::bound($raw,$authorized,$installed);$root=self::root($base);
        $target=$root.DIRECTORY_SEPARATOR.$m['id'];$manifestSha=hash('sha256',$raw);$packageSha=hash('sha256',$envelope);
        if(is_dir($target)&&!is_link($target))return self::verifyTree($target,$manifestSha,$packageSha,$authorized,$installed);
        if(file_exists($target)||is_link($target))self::fail('Unsafe runtime candidate destination.');
        $tmp=$root.DIRECTORY_SEPARATOR.'.runtime-stage-'.bin2hex(random_bytes(12));
        if(!mkdir($tmp,0700))self::fail('Cannot create runtime stage.');
        try{
            self::check($archive,$m,$tmp);
            self::write($tmp.'/.runtime-manifest.json',$raw);self::write($tmp.'/.runtime-package.json',$envelope);
            self::verifyTree($tmp,$manifestSha,$packageSha,$authorized,$installed);
            if(file_exists($target)||!rename($tmp,$target))self::fail('Cannot publish inactive runtime stage.');
            return self::verifyTree($target,$manifestSha,$packageSha,$authorized,$installed);
        }finally{self::remove($tmp);}
    }
    public static function verifyTree(string $dir,string $manifestSha,string $packageSha,array $authorized,array $installed):array{
        $root=self::root($dir);$raw=PosUpdateTrust::read($root.'/.runtime-manifest.json',self::MAX_MANIFEST);$envelope=PosUpdateTrust::read($root.'/.runtime-package.json');
        if(!hash_equals($manifestSha,hash('sha256',$raw))||!hash_equals($packageSha,hash('sha256',$envelope)))self::fail('Runtime staged evidence changed.');
        $m=self::bound($raw,$authorized,$installed);$files=self::records($m['files'],$m['components'],false);$found=[];$dirs=[];
        foreach(array_keys($files) as $name){$parts=explode('/',$name);array_pop($parts);while($parts){$dirs[implode('/',$parts)]=true;array_pop($parts);}}
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
        foreach($it as $entry){
            $p=$entry->getPathname();$name=str_replace(DIRECTORY_SEPARATOR,'/',substr($p,strlen($root)+1));
            if($entry->isLink()||realpath($p)!==$p)self::fail('Runtime stage contains a link.');
            if($entry->isDir()){if(!isset($dirs[$name]))self::fail('Unexpected runtime staged directory.');continue;}
            if(in_array($name,['.runtime-manifest.json','.runtime-package.json'],true))continue;
            if(!isset($files[$name])||!$entry->isFile()||$entry->getSize()!==$files[$name]['bytes']||!hash_equals($files[$name]['sha256'],self::hash($p)))self::fail('Runtime staged file changed.');
            $found[$name]=true;
        }
        if(count($found)!==count($files))self::fail('Missing runtime staged files.');
        return ['id'=>$m['id'],'sequence'=>$m['sequence'],'version'=>$m['version'],'components'=>$m['components'],'path'=>$root,'manifest_sha256'=>$manifestSha,'package_sha256'=>$packageSha,'archive_sha256'=>$m['archive_sha256'],'active'=>false];
    }
}
