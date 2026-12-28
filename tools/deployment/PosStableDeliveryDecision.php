<?php
declare(strict_types=1);
require_once __DIR__.'/PosFreshInstallerReview.php';
final class PosStableDeliveryDecision
{
    private const PREFIX="POS-STABLE-SUPERVISED-DELIVERY-v1:";
    private const INITIAL="POS-STABLE-LOCAL-FIRST-INSTALL-v1:";
    private static function fail(string $m):never{throw new RuntimeException($m);}
    private static function hash(string $path):string{
        if(!is_file($path)||is_link($path)||filesize($path)<1||filesize($path)>1073741824)self::fail('Unsafe reviewed delivery input.');
        return hash_file('sha256',$path)?:self::fail('Cannot read reviewed file.');
    }
    private static function hex(mixed $v,int $n=64):bool{return is_string($v)&&strlen($v)===$n&&ctype_xdigit($v);}
    private static function pin(string $path,string $sha):void{if(!self::hex($sha)||!hash_equals(strtolower($sha),self::hash($path)))self::fail('Independent delivery pin mismatch.');}
    private static function receipt(string $path):array{
        $raw=PosUpdateTrust::read($path,1048576);
        if(str_starts_with($raw,"\xef\xbb\xbf"))$raw=substr($raw,3);
        $v=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($v))self::fail('Invalid reviewed receipt.');return $v;
    }
    private static function equal(mixed $a,mixed $b):bool{return is_string($a)&&is_string($b)&&strcasecmp($a,$b)===0;}
    private static function check(array $a,array $values):void{foreach($values as $k=>$v)if(!array_key_exists($k,$a)||$a[$k]!==$v)self::fail('Unconfirmed delivery evidence field '.$k.'.');}
    private static function same(array $a,string $k,array $b,string $l):void{if(!self::equal($a[$k]??null,$b[$l]??null))self::fail('Reviewed delivery identity differs at '.$k.'.');}
    private static function verifyRecord(string $raw,string $prefix,string $kind,string $public):string{
        $r=PosUpdateTrust::decodeCanonical($raw,1048576);
        $keys=array_keys($r);sort($keys,SORT_STRING);
        if($keys!==['key_id','kind','payload','signature']||$r['kind']!==$kind||$r['key_id']!==PosUpdateTrust::publicKeyId($public))self::fail('Wrong decision signer identity.');
        $payload=base64_decode($r['payload'],true);$sig=base64_decode($r['signature'],true);
        if($payload===false||$sig===false||openssl_verify($prefix.$kind."\n".$payload,$sig,$public,OPENSSL_ALGO_SHA256)!==1)self::fail('Invalid exact decision role signature.');
        return $payload;
    }
    private static function signRecord(string $kind,string $payload,string $keyPath,string $pass,string $public):string{
        $secret=PosUpdateTrust::read($keyPath,65536);
        try{
            if(!str_starts_with($secret,'-----BEGIN ENCRYPTED PRIVATE KEY-----')||strlen($pass)<16||strlen($pass)>128||preg_match('/[\x00-\x1f\x7f]/',$pass))self::fail('Encrypted offline role required.');
            $k=openssl_pkey_get_private($secret,$pass);$id=PosUpdateTrust::publicKeyId($public);
            if(!$k||PosUpdateTrust::publicKeyId(openssl_pkey_get_details($k)['key']??'')!==$id||!openssl_sign(self::PREFIX.$kind."\n".$payload,$sig,$k,OPENSSL_ALGO_SHA256))self::fail('Cannot sign independently pinned delivery role.');
            return PosUpdateTrust::canonical(['kind'=>$kind,'key_id'=>$id,'payload'=>base64_encode($payload),'signature'=>base64_encode($sig)]);
        }finally{if(function_exists('sodium_memzero')){sodium_memzero($secret);sodium_memzero($pass);}}
    }
    private static function newWrite(string $path,string $bytes):void{
        $f=fopen($path,'xb');if(!$f)self::fail('Never overwrite delivery review.');
        try{if(fwrite($f,$bytes)!==strlen($bytes)||!fflush($f))self::fail('Cannot persist delivery review.');}finally{fclose($f);}
    }
    public static function facts(string $initial,string $public,string $payload,string $candidate,string $signed,string $acceptance,array $pins,int $now):array{
        foreach([$initial,$public,$payload,$candidate,$signed] as $dir)if(!is_dir($dir)||is_link($dir))self::fail('Dedicated reviewed local directories required.');
        $paths=['initial'=>$initial.'/INITIAL-PUBLIC.json','custody'=>$public.'/stable-root-public.json','root'=>$initial.'/root.json','payload'=>$payload.'/payload/customer-payload.json','inventory'=>$payload.'/payload.inventory.json','candidate'=>$candidate.'/candidate.json','signing'=>$signed.'/SUPERVISED-SIGNING-PUBLIC.json','acceptance'=>$acceptance];
        $keys=array_keys($pins);sort($keys,SORT_STRING);$required=array_keys($paths);sort($required,SORT_STRING);if($keys!==$required)self::fail('Independent pin for every reviewed receipt required.');
        foreach($paths as $name=>$path)self::pin($path,$pins[$name]);
        $i=self::receipt($paths['initial']);$custody=self::receipt($paths['custody']);$profile=self::receipt($paths['payload']);$c=self::receipt($paths['candidate']);$s=self::receipt($paths['signing']);$a=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($acceptance,1048576));
        self::check($i,['state'=>'owner_stable_initial_candidate_signed','fixture_only'=>false,'domain'=>'stable','scope'=>'owner-workstation-initial-test-only','commercial_approved'=>false,'publication_authorized'=>false,'installed'=>false,'actual_machine_verified'=>false]);
        self::check($custody,['state'=>'owner_stable_root_custody_ready','fixture_only'=>false,'offline_copy_verified'=>true,'root_threshold'=>2,'root_key_count'=>3,'commercial_approved'=>false,'publication_authorized'=>false]);
        self::check($c,['state'=>'unsigned_customer_envelope_candidate','domain'=>'stable','commercial_approved'=>false,'published'=>false,'windows_signing_completed'=>false,'actual_machine_verified'=>false]);
        self::check($s,['state'=>'supervised_stable_exe_signed','domain'=>'stable','commercial_approved'=>false,'published'=>false,'public_publisher'=>false,'windows_signing_completed'=>true,'actual_machine_verified'=>false,'temporary_private_key_removed'=>true,'root_trust'=>false,'publisher_trust'=>false,'machine_root_trust'=>false,'machine_publisher_trust'=>false]);
        self::check($a,['format'=>1,'kind'=>'epro-pos-stable-owner-field-acceptance','state'=>'owner_stable_exe_physical_acceptance','domain'=>'stable','actual_machine_verified'=>true,'owner_attested'=>true,'commercial_approved'=>false,'published'=>false,'installer_exit_code'=>0,'services_running'=>true,'http_status'=>200,'http_ready'=>true,'manager_identity_verified'=>true,'application_files_verified'=>true,'open_shifts'=>0,'backup_verified'=>true,'root_trust'=>false,'publisher_trust'=>false,'machine_root_trust'=>false,'machine_publisher_trust'=>false,'arabic_default'=>true,'yemen_currency_default'=>true,'category_defaults_17'=>true,'typed_category_persisted'=>true,'offline_sale_verified'=>true,'shift_verified'=>true,'printer_verified'=>false,'barcode_verified'=>false,'mobile_verified'=>false]);
        foreach(['wizard_receipt_sha256','backup_sha256','backup_receipt_sha256'] as $k)if(!self::hex($a[$k]??null))self::fail('Physical acceptance evidence receipt digest missing.');
        if(!is_int($a['verified_at']??null)||$a['verified_at']>$now+60||$a['verified_at']<$now-86400||($i['expires_at']??0)<=$now)self::fail('Actual owner acceptance or initial trust expired.');
        self::same($i,'root_sha256',$custody,'root_sha256');self::pin($initial.'/root.json',$i['root_sha256']);self::pin($public.'/root.json',$i['root_sha256']);
        PosUpdateTrust::bootstrap(PosUpdateTrust::read($initial.'/root.json'),$i['root_sha256'],'stable',$now);
        $pinsLower=array_map('strtolower',$pins);
        if($pinsLower['root']!==$i['root_sha256']||$pinsLower['inventory']!==strtolower($c['inventory_sha256'])||$pinsLower['payload']!==strtolower($c['profile_sha256'])||$pinsLower['candidate']!==strtolower($s['candidate_receipt_sha256']))self::fail('Physical acceptance evidence chain differs.');
        self::same($s,'unsigned_exe_sha256',$c,'unsigned_exe_sha256');self::same($s,'certificate_der_sha256',$c,'certificate_der_sha256');self::same($s,'certificate_thumbprint',$c,'certificate_thumbprint');
        self::same($i,'application_release',$s,'release');self::same($i,'application_release',$c,'release');
        self::pin($signed.'/epro-POS-Setup.exe',$s['signed_exe_sha256']);self::pin($signed.'/epro-POS-Supervised-Public.cer',$s['certificate_der_sha256']);
        if(strtoupper(sha1_file($signed.'/epro-POS-Supervised-Public.cer'))!==strtoupper($s['certificate_thumbprint']))self::fail('Temporary certificate fingerprint differs.');
        foreach(['signed_exe_sha256','certificate_der_sha256','certificate_thumbprint'] as $k)self::same($a,$k,$s,$k);
        foreach(['inventory_sha256','profile_sha256'] as $k)self::same($a,$k,$c,$k);
        self::same($a,'root_sha256',$i,'root_sha256');self::same($a,'release',$i,'application_release');
        foreach(['application_archive_sha256','application_manifest_sha256'] as $k)self::same($a,$k,$i,$k);
        self::same($a,'manager_release',$i['manager'],'manager_id');self::same($a,'manager_archive_sha256',$i['manager'],'archive_sha256');self::same($a,'manager_manifest_sha256',$i['manager'],'manifest_sha256');
        self::same($a,'candidate_receipt_sha256',$pinsLower,'candidate');self::same($a,'signing_receipt_sha256',$pinsLower,'signing');
        $review=$profile['review']??null;if(!is_array($review))self::fail('Missing reviewed payload profile.');
        foreach(['application_archive_sha256','application_manifest_sha256','root_sha256','context_sha256','runtime_manifest_sha256','publisher_key_sha256'] as $k)self::same($review,$k,$i,$k);
        self::same($review,'release',$i,'application_release');self::same($review['manager'],'manager_id',$i['manager'],'manager_id');
        foreach(['archive_sha256','manifest_sha256','catalog_sha256','package_sha256'] as $k)self::same($review['manager'],$k,$i['manager'],$k);
        $plan=PosUpdateTrust::read($initial.'/review-plan.json',1048576);self::pin($initial.'/review-plan.json',$i['plan_sha256']);$p=PosUpdateTrust::decodeCanonical($plan);
        self::check($p,['domain'=>'stable','scope'=>'owner-workstation-initial-test-only','commercial_approved'=>false,'publication_authorized'=>false]);
        $owner=PosUpdateTrust::read($public.'/owner.pem',8192);$reviewer=PosUpdateTrust::read($public.'/reviewer.pem',8192);
        foreach(['owner'=>$owner,'reviewer'=>$reviewer] as $role=>$pem){$id=PosUpdateTrust::publicKeyId($pem);if($id!==($custody['public_key_ids'][$role]??null)||$id!==($p['facts']['public_key_ids'][$role]??null))self::fail('Independent Stable role identity differs.');}
        if(PosUpdateTrust::publicKeyId($owner)===PosUpdateTrust::publicKeyId($reviewer))self::fail('Independent roles required.');
        $rw=PosUpdateTrust::read($initial.'/reviewer-record.json',1048576);$ow=PosUpdateTrust::read($initial.'/owner-record.json',1048576);
        self::pin($initial.'/reviewer-record.json',$i['review_sha256']);self::pin($initial.'/owner-record.json',$i['owner_decision_sha256']);
        if(self::verifyRecord($rw,self::INITIAL,'review-plan',$reviewer)!==$plan)self::fail('Initial review payload differs.');
        $od=PosUpdateTrust::decodeCanonical(self::verifyRecord($ow,self::INITIAL,'owner-decision',$owner));
        self::check($od,['kind'=>'pos-stable-local-initial-owner-decision','scope'=>'owner-workstation-initial-test-only','plan_sha256'=>$i['plan_sha256'],'review_sha256'=>$i['review_sha256'],'commercial_approved'=>false,'publication_authorized'=>false]);
        self::pin($initial.'/application/release.zip',$i['application_archive_sha256']);self::pin($initial.'/application/manifest.json',$i['application_manifest_sha256']);
        self::pin($initial.'/publisher-public.pem',$i['publisher_key_sha256']);self::pin($initial.'/context.json',$i['context_sha256']);
        $ar=PosRelease::verify($initial.'/application/release.zip',$initial.'/application/manifest.json',$initial.'/application/manifest.sig',$initial.'/publisher-public.pem');
        if(!$ar['verified']||$ar['id']!==$i['application_release']||$ar['sequence']!==1)self::fail('Initial signed app verification failed.');
        $mr=PosFreshManagerPreflight::verify(PosUpdateTrust::read($initial.'/root.json'),$i['root_sha256'],'stable',PosUpdateTrust::read($initial.'/context.json',65536),$i['context_sha256'],$initial.'/manager-1',$now);
        foreach(['manager_id','archive_sha256','manifest_sha256','package_sha256','catalog_sha256'] as $k)self::same($mr,$k,$i['manager'],$k);
        return ['pins'=>$pinsLower,'signed_exe_sha256'=>strtolower($s['signed_exe_sha256']),'certificate_der_sha256'=>strtolower($s['certificate_der_sha256']),'certificate_thumbprint'=>strtoupper($s['certificate_thumbprint']),'inventory_sha256'=>$pinsLower['inventory'],'profile_sha256'=>$pinsLower['payload'],'root_sha256'=>$i['root_sha256'],'application_release'=>$i['application_release'],'application_archive_sha256'=>$i['application_archive_sha256'],'application_manifest_sha256'=>$i['application_manifest_sha256'],'manager_release'=>$mr['manager_id'],'manager_archive_sha256'=>$mr['archive_sha256'],'manager_manifest_sha256'=>$mr['manifest_sha256'],'context_sha256'=>$i['context_sha256'],'runtime_manifest_sha256'=>$i['runtime_manifest_sha256'],'initial_plan_sha256'=>$i['plan_sha256'],'initial_review_sha256'=>$i['review_sha256'],'initial_owner_decision_sha256'=>$i['owner_decision_sha256'],'owner_key_id'=>PosUpdateTrust::publicKeyId($owner),'reviewer_key_id'=>PosUpdateTrust::publicKeyId($reviewer),'acceptance_verified_at'=>$a['verified_at'],'expires_at'=>min($i['expires_at'],$now+86400)];
    }

    public static function plan(array $facts,string $ref,int $now):array{
        if(!preg_match('/\A[a-z][a-z0-9-]{7,39}\z/D',$ref)||$facts['expires_at']<=$now+60)self::fail('One opaque local customer/device reference and valid acceptance required.');
        return ['format'=>1,'kind'=>'epro-pos-stable-supervised-delivery-plan','scope'=>'one-supervised-customer-device','customer_device_ref'=>$ref,'domain'=>'stable','issued_at'=>$now,'expires_at'=>$facts['expires_at'],'public_publisher'=>false,'portal_approval'=>false,'publication_authorized'=>false,'published'=>false,'commercial_approved'=>false,'facts'=>$facts];
    }
    public static function checkPlan(string $raw,string $pin,array $facts,int $now):array{
        if(!self::hex($pin)||hash('sha256',$raw)!==strtolower($pin))self::fail('Independent delivery plan digest mismatch.');
        $p=PosUpdateTrust::decodeCanonical($raw,1048576);
        $f=$p['facts']??null;if(!is_array($f)||($p['expires_at']??0)<=$now||($p['issued_at']??PHP_INT_MAX)>$now+60||$p['expires_at']>($facts['expires_at']??0))self::fail('Delivery decision expired.');
        $facts['expires_at']=$f['expires_at'];
        if(PosUpdateTrust::canonical(self::plan($facts,$p['customer_device_ref'],$p['issued_at']))!==$raw)self::fail('Exact reviewed delivery facts changed.');
        return $p;
    }
    public static function sign(string $raw,string $pin,array $facts,string $public,string $keys,string $out,array $passes,int $now):array{
        $p=self::checkPlan($raw,$pin,$facts,$now);$reviewer=PosUpdateTrust::read($public.'/reviewer.pem',8192);$owner=PosUpdateTrust::read($public.'/owner.pem',8192);
        if(PosUpdateTrust::publicKeyId($reviewer)!==$facts['reviewer_key_id']||PosUpdateTrust::publicKeyId($owner)!==$facts['owner_key_id'])self::fail('Reviewed roles differ.');
        try{
            $review=self::signRecord('delivery-review',$raw,$keys.'/reviewer/private.pem',$passes['reviewer'],$reviewer);
            $decision=PosUpdateTrust::canonical(['format'=>1,'kind'=>'epro-pos-stable-supervised-delivery-decision','scope'=>'one-supervised-customer-device','customer_device_ref'=>$p['customer_device_ref'],'delivery_plan_sha256'=>strtolower($pin),'review_sha256'=>hash('sha256',$review),'signed_exe_sha256'=>$facts['signed_exe_sha256'],'expires_at'=>$p['expires_at'],'approved_for_one_supervised_install'=>true,'published'=>false,'public_publisher'=>false,'portal_approval'=>false,'publication_authorized'=>false,'commercial_approved'=>false]);
            $signed=self::signRecord('owner-delivery-decision',$decision,$keys.'/owner/private.pem',$passes['owner'],$owner);
            $receipt=PosUpdateTrust::canonical(['format'=>1,'kind'=>'epro-pos-stable-supervised-delivery-record','plan'=>$p,'review'=>PosUpdateTrust::decodeCanonical($review),'owner'=>PosUpdateTrust::decodeCanonical($signed)]);
            $proof=self::verify($receipt,$reviewer,$owner,$facts['reviewer_key_id'],$facts['owner_key_id'],$now);
            self::newWrite($out,$receipt);return $proof;
        }finally{foreach($passes as &$pass)if(is_string($pass)&&function_exists('sodium_memzero'))sodium_memzero($pass);}
    }
    public static function verify(string $receipt,string $reviewer,string $owner,string $reviewerPin,string $ownerPin,int $now):array{
        if(PosUpdateTrust::publicKeyId($reviewer)!==$reviewerPin||PosUpdateTrust::publicKeyId($owner)!==$ownerPin||$reviewerPin===$ownerPin)self::fail('Independent delivery roles must match.');
        $r=PosUpdateTrust::decodeCanonical($receipt,1048576);
        self::check($r,['kind'=>'epro-pos-stable-supervised-delivery-record','format'=>1]);
        $plan=PosUpdateTrust::canonical($r['plan']);$review=PosUpdateTrust::canonical($r['review']);$ownerRecord=PosUpdateTrust::canonical($r['owner']);
        if(self::verifyRecord($review,self::PREFIX,'delivery-review',$reviewer)!==$plan)self::fail('Delivery review signature mismatch.');
        $p=$r['plan'];$facts=$p['facts'];
        if(PosUpdateTrust::canonical(self::plan($facts,$p['customer_device_ref'],$p['issued_at']))!==$plan||$p['expires_at']<=$now||$p['issued_at']>$now+60||$p['expires_at']-$p['issued_at']>86400)self::fail('Expired or invalid delivery review.');
        $d=PosUpdateTrust::decodeCanonical(self::verifyRecord($ownerRecord,self::PREFIX,'owner-delivery-decision',$owner));
        self::check($d,['format'=>1,'kind'=>'epro-pos-stable-supervised-delivery-decision','scope'=>'one-supervised-customer-device','customer_device_ref'=>$p['customer_device_ref'],'delivery_plan_sha256'=>hash('sha256',$plan),'review_sha256'=>hash('sha256',$review),'signed_exe_sha256'=>$facts['signed_exe_sha256'],'expires_at'=>$p['expires_at'],'approved_for_one_supervised_install'=>true,'published'=>false,'public_publisher'=>false,'portal_approval'=>false,'publication_authorized'=>false,'commercial_approved'=>false]);
        return ['state'=>'one_supervised_customer_delivery_record_verified','record_sha256'=>hash('sha256',$receipt),'customer_device_ref'=>$p['customer_device_ref'],'signed_exe_sha256'=>$facts['signed_exe_sha256'],'certificate_der_sha256'=>$facts['certificate_der_sha256'],'certificate_thumbprint'=>$facts['certificate_thumbprint'],'expires_at'=>$p['expires_at'],'approved_for_one_supervised_install'=>true,'actual_customer_install_verified'=>false,'published'=>false,'public_publisher'=>false,'portal_approval'=>false,'publication_authorized'=>false,'commercial_approved'=>false];
    }
}
