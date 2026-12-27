<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosFreshManagerPreflight.php';
$r=sys_get_temp_dir().'/pos-fresh-manager-review-'.bin2hex(random_bytes(8));mkdir($r,0700);
register_shutdown_function(static function()use($r):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $e){if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($r);});
$n=0;
function check(bool $ok,string $name):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$n.': '.$name.PHP_EOL;}
function deny(callable $f,string $name):void{try{$f();}catch(Throwable){check(true,$name);return;}check(false,$name);}
function put(string $path,string $bytes):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$bytes);}
function fkey():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('fixture key');}
function pem(OpenSSLAsymmetricKey $key):string{return openssl_pkey_get_details($key)['key'];}
function kid(OpenSSLAsymmetricKey $key):string{return PosUpdateTrust::publicKeyId(pem($key));}
function snapshot(string $root):array{
    $state=[];foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $file){
        $state[substr($file->getPathname(),strlen($root)+1)]=$file->isDir()?'<directory>':hash_file('sha256',$file->getPathname());
    }ksort($state,SORT_STRING);return $state;
}
function invokeCli(array $args):array{
    $proc=proc_open([PHP_BINARY,dirname(__DIR__).'/deployment/pos-fresh-manager-preflight.php',...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('merely a read-only fixture');fclose($pipes[0]);
    $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($proc),$stdout,$stderr];
}
$now=time();$schema=20261224030000;$runtime=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
$src=$r.'/source';$out=$r.'/built';$delivery=$r.'/delivery';mkdir($out);mkdir($delivery);
foreach(PosManagerRelease::FILES as $f)put($src.'/'.$f,'synthetic fixture:'.$f);
$build=PosManagerRelease::build($src,'1.0.0',str_repeat('a',40),1,$out,1760000000);
$m=PosManagerRelease::inspect($build['directory'].'/release.zip',$build['directory'].'/manifest.json');
$rk=fkey();$ck=fkey();$pk=fkey();
$root=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,
    'keys'=>array_map(static fn($k)=>['id'=>kid($k),'pem'=>pem($k)],[$rk,$ck,$pk]),'roles'=>['root'=>['keyids'=>[kid($rk)],'threshold'=>1],'catalog'=>['keyids'=>[kid($ck)],'threshold'=>1],'package'=>['keyids'=>[kid($pk)],'threshold'=>1]]],$rk);
$anchor=hash('sha256',$root);
$context=['format'=>1,'domain'=>'beta','application_sequence'=>1,'runtime_versions'=>$runtime,'schema_version'=>$schema];
$contextRaw=PosUpdateTrust::canonical($context);$contextPin=hash('sha256',$contextRaw);
put($r.'/root.json',$root);put($r.'/context.json',$contextRaw);
$p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'beta','root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+86400,
    'release_id'=>$m['id'],'version'=>$m['version'],'source_commit'=>$m['commit'],'sequence'=>1,'package_type'=>'manager','visibility'=>'private','approval_sha256'=>str_repeat('b',64),'notes'=>'Synthetic first launch fixture',
    'archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>hash_file('sha256',$build['directory'].'/manifest.json'),
    'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'0.0.0','manager_max'=>'0.0.0','runtime_min'=>$runtime,'runtime_max'=>$runtime,
    'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$schema,'migration'=>'none','from_sequence_min'=>0,'from_sequence_max'=>0]];
$pkg=PosUpdateTrust::sign($p,$pk);
$catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>1,'root_version'=>1,'issued_at'=>$now-5,'expires_at'=>$now+3600,
    'packages'=>[['release_id'=>$p['release_id'],'package_type'=>'manager','sequence'=>1,'visibility'=>'private','envelope_sha256'=>hash('sha256',$pkg),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']]]],$ck);
put($delivery.'/catalog.json',$catalog);put($delivery.'/package.json',$pkg);
foreach(['release.zip','manifest.json'] as $f)copy($build['directory'].'/'.$f,$delivery.'/'.$f);
$verify=fn() => PosFreshManagerPreflight::verify($root,$anchor,'beta',$contextRaw,$contextPin,$delivery,$now);
$before=snapshot($r);$result=$verify();
check($result['state']==='initial_manager_preflight'&&$result['payload_verified']&&$result['manager_sequence']===1&&$result['manager_id']===$m['id']&&!$result['installed']&&!$result['actual_machine_verified']&&!$result['commercial_approved'],'initial signed delivery verified without claiming installation or commercial approval');
check(snapshot($r)===$before,'successful preflight creates no installation, descriptors, keys, or files');
$cli=invokeCli([$r.'/root.json',$anchor,'beta',$r.'/context.json',$contextPin,$delivery]);
check($cli[0]===0&&json_decode($cli[1],true,16,JSON_THROW_ON_ERROR)===$result&&$cli[2]==='','CLI returns identical read-only proof');
deny(fn()=>PosFreshManagerPreflight::verify($root,str_repeat('0',64),'beta',$contextRaw,$contextPin,$delivery,$now),'wrong independent root rejected');
deny(fn()=>PosFreshManagerPreflight::verify($root,$anchor,'beta',$contextRaw,str_repeat('0',64),$delivery,$now),'wrong independent context rejected');
deny(fn()=>PosFreshManagerPreflight::verify($root,$anchor,'stable',$contextRaw,$contextPin,$delivery,$now),'Beta context and root cannot be relabelled Stable');
$stable=PosUpdateTrust::canonical(array_replace($context,['domain'=>'stable']));
deny(fn()=>PosFreshManagerPreflight::verify($root,$anchor,'stable',$stable,hash('sha256',$stable),$delivery,$now),'re-pinned Stable context cannot trust a Beta root');
deny(fn()=>PosFreshManagerPreflight::verify($root,$anchor,'beta',$contextRaw,$contextPin,$delivery,$now+86401),'expired material rejected');
foreach([
    ['application_sequence'=>2],
    ['schema_version'=>$schema+1],
    ['runtime_versions'=>array_replace($runtime,['vc'=>'14.52.37029.0'])],
    ['runtime_versions'=>array_diff_key($runtime,['vc'=>null])],
    ['runtime_versions'=>array_replace($runtime,['php'=>'9.0.0'])],
    ['domain'=>'stable'],
    ['extra'=>'unexpected']
] as $change){
    $raw=PosUpdateTrust::canonical(array_replace($context,$change));
    deny(fn()=>PosFreshManagerPreflight::verify($root,$anchor,'beta',$raw,hash('sha256',$raw),$delivery,$now),'incompatible context '.array_key_first($change).' denied');
}
foreach(['catalog.json','package.json','manifest.json','release.zip'] as $f){
    $path=$delivery.'/'.$f;$bytes=file_get_contents($path);put($path,str_repeat('x',strlen($bytes)));
    deny($verify,'changed '.$f.' refused before setup');
    put($path,$bytes);
}
put($delivery.'/extra.txt','not part of manager delivery');
deny($verify,'unexpected delivery file refused');unlink($delivery.'/extra.txt');
$failed=invokeCli([$r.'/root.json',$anchor,'beta',$r.'/context.json',str_repeat('0',64),$delivery]);
check($failed[0]!==0&&$failed[1]===''&&str_contains($failed[2],'preflight rejected'),'CLI fails closed without path/output disclosure');
check(snapshot($r)===$before,'all rejected cases left immutable inputs unchanged and created no new installation');
echo "Fresh manager preflight: $n checks passed.\n";
