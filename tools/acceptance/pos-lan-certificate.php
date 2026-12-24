<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosLanCertificate.php';
$root=sys_get_temp_dir().'/pos-lan-cert-test-'.bin2hex(random_bytes(8));mkdir($root,0700);
register_shutdown_function(static function()use($root):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $e){if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($root);});
$count=0;
function check(bool $ok,string $name):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.++$count.': '.$name.PHP_EOL;}
function rejects(callable $fn,string $name):void{try{$fn();}catch(Throwable){check(true,$name);return;}check(false,$name);}
$pass='Fixture-Only-Offline-CA!';$store='TEST-SHOP';$ip='192.168.1.123';
rejects(fn()=>PosLanCertificate::createCa($root.'/short',$store,'short'),'short CA passphrase rejected');
$ca=PosLanCertificate::createCa($root.'/ca',$store,$pass);
check(str_contains(file_get_contents($root.'/ca/ca-key.pem'),'ENCRYPTED'),'CA private key is encrypted');
check(openssl_pkey_get_private(file_get_contents($root.'/ca/ca-key.pem'),'wrong')===false,'incorrect offline CA password cannot unlock key');
check(strlen($ca['ca_fingerprint_sha256'])===64&&filesize($root.'/ca/ca.crt')>0,'public DER CA and fingerprint created');
rejects(fn()=>PosLanCertificate::request($root.'/public',$store,'8.8.8.8'),'public IP certificate request rejected');
rejects(fn()=>PosLanCertificate::request($root.'/loopback',$store,'127.0.0.1'),'loopback alone cannot replace approved LAN address');
$csr=PosLanCertificate::request($root.'/server',$store,$ip);
check($csr['private_key_remains_local']&&!file_exists($root.'/server/ca-key.pem'),'server retains its own key without CA private key');
rejects(fn()=>PosLanCertificate::sign($root.'/ca',$csr['csr'],$store,$ip,$root.'/server/wrong-pass.pem','Fixture-Wrong-Offline-Pass!'),'signature requires correct offline CA key');
rejects(fn()=>PosLanCertificate::sign($root.'/ca',$csr['csr'],'OTHER-SHOP',$ip,$root.'/server/other.pem',$pass),'other store identity rejected');
PosLanCertificate::sign($root.'/ca',$csr['csr'],$store,$ip,$root.'/server/server.pem',$pass);
$verified=PosLanCertificate::verify($root.'/ca/ca.pem',$root.'/server/server.pem',$root.'/server/server-key.pem',$ip,$ca['ca_fingerprint_sha256']);
check($verified['verified']&&$verified['loopback']==='127.0.0.1','certificate chain, exact SAN, private key and fingerprint verified');
rejects(fn()=>PosLanCertificate::verify($root.'/ca/ca.pem',$root.'/server/server.pem',$root.'/server/server-key.pem','192.168.1.124',$ca['ca_fingerprint_sha256']),'different private IP refused');
rejects(fn()=>PosLanCertificate::verify($root.'/ca/ca.pem',$root.'/server/server.pem',$root.'/server/server-key.pem',$ip,str_repeat('0',64)),'wrong independently pinned CA fingerprint refused');
PosLanCertificate::request($root.'/second-server',$store,$ip);
rejects(fn()=>PosLanCertificate::verify($root.'/ca/ca.pem',$root.'/server/server.pem',$root.'/second-server/server-key.pem',$ip,$ca['ca_fingerprint_sha256']),'wrong server private key refused');
$other=PosLanCertificate::createCa($root.'/other-ca','OTHER-SHOP',$pass);
rejects(fn()=>PosLanCertificate::verify($root.'/other-ca/ca.pem',$root.'/server/server.pem',$root.'/server/server-key.pem',$ip,$other['ca_fingerprint_sha256']),'different pinned CA cannot verify server leaf');
rejects(fn()=>PosLanCertificate::sign($root.'/ca',$csr['csr'],$store,$ip,$root.'/server/server.pem',$pass),'existing certificate never overwritten');
echo "LAN certificate acceptance: $count checks passed.\n";
