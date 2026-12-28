<?php
declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosStableDeliveryDecision.php';
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true')exit(1);
$base=(getenv('RUNNER_TEMP')?:sys_get_temp_dir()).'/pos-delivery-record-fixture-'.bin2hex(random_bytes(8));mkdir($base);
register_shutdown_function(static function()use($base):void{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $p){if($p->isDir()&&!$p->isLink())rmdir($p->getPathname());else unlink($p->getPathname());}rmdir($base);});
function deny(callable $f,string $label):void{try{$f();}catch(Throwable){echo "PASS ".$label.PHP_EOL;return;}throw new RuntimeException('Expected rejection: '.$label);}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('Failed: '.$label);echo "PASS ".$label.PHP_EOL;}
$pub=$base.'/public';$keys=$base.'/keys';mkdir($pub);mkdir($keys);$passes=[];$ids=[];$pems=[];
foreach(['reviewer','owner'] as $role){
    mkdir($keys.'/'.$role);$p=openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('fixture key');
    $passes[$role]='disposable-test-only-'.$role.'-'.bin2hex(random_bytes(8));
    if(!openssl_pkey_export($p,$pem,$passes[$role]))throw new RuntimeException('fixture encrypted key');
    file_put_contents($keys.'/'.$role.'/private.pem',$pem);
    $pems[$role]=openssl_pkey_get_details($p)['key'];$ids[$role]=PosUpdateTrust::publicKeyId($pems[$role]);file_put_contents($pub.'/'.$role.'.pem',$pems[$role]);
}
$now=time();
$facts=['expires_at'=>$now+3600,'reviewer_key_id'=>$ids['reviewer'],'owner_key_id'=>$ids['owner'],'signed_exe_sha256'=>str_repeat('a',64),'certificate_der_sha256'=>str_repeat('b',64),'certificate_thumbprint'=>str_repeat('C',40)];
$p=PosStableDeliveryDecision::plan($facts,'fixture-customer-device',$now);$raw=PosUpdateTrust::canonical($p);$pin=hash('sha256',$raw);$out=$base.'/decision.json';
deny(fn()=>PosStableDeliveryDecision::sign($raw,str_repeat('0',64),$facts,$pub,$keys,$out,$passes,$now),'wrong independently reviewed plan digest rejected');
$bad=$facts;$bad['signed_exe_sha256']=str_repeat('d',64);
deny(fn()=>PosStableDeliveryDecision::sign($raw,$pin,$bad,$pub,$keys,$out,$passes,$now),'signed EXE substitution refused');
deny(fn()=>PosStableDeliveryDecision::plan($facts,'not a local ref',$now),'invalid customer device reference refused');
$proof=PosStableDeliveryDecision::sign($raw,$pin,$facts,$pub,$keys,$out,$passes,$now);
check($proof['state']==='one_supervised_customer_delivery_record_verified'&&$proof['approved_for_one_supervised_install']&&!$proof['actual_customer_install_verified']&&!$proof['published']&&!$proof['public_publisher']&&!$proof['commercial_approved'],'exact disposable signed decision, no publication or machine verification');
$record=file_get_contents($out);
check(PosStableDeliveryDecision::verify($record,$pems['reviewer'],$pems['owner'],$ids['reviewer'],$ids['owner'],$now)===$proof,'separate public verification succeeds');
deny(fn()=>PosStableDeliveryDecision::verify($record,$pems['owner'],$pems['reviewer'],$ids['owner'],$ids['reviewer'],$now),'role substitution refused');
deny(fn()=>PosStableDeliveryDecision::verify($record,$pems['reviewer'],$pems['owner'],$ids['reviewer'],$ids['owner'],$now+3601),'expired delivery refused');
$t=PosUpdateTrust::decodeCanonical($record);$t['plan']['customer_device_ref']='fixture-another-device';
deny(fn()=>PosStableDeliveryDecision::verify(PosUpdateTrust::canonical($t),$pems['reviewer'],$pems['owner'],$ids['reviewer'],$ids['owner'],$now),'reference substitution refused');
deny(fn()=>PosStableDeliveryDecision::sign($raw,$pin,$facts,$pub,$keys,$out,$passes,$now),'no overwrite of existing signed decision');
echo 'Synthetic record signature boundary only; no actual physical evidence/customer approval claimed.',PHP_EOL;
