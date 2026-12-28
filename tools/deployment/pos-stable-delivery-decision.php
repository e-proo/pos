<?php
declare(strict_types=1);
require __DIR__.'/PosStableDeliveryDecision.php';
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');
try{
    // Pins file is independently transmitted/reviewed canonical JSON,
    // not generated from the input folders by this helper.
    $action=$argv[1]??'';$now=time();
    if($action==='verify'){
        if($argc!==7)throw new RuntimeException('verify RECORD REVIEWER_PEM OWNER_PEM REVIEWER_KEY_ID OWNER_KEY_ID');
        $proof=PosStableDeliveryDecision::verify(PosUpdateTrust::read($argv[2],1048576),PosUpdateTrust::read($argv[3],8192),PosUpdateTrust::read($argv[4],8192),$argv[5],$argv[6],$now);
    }else{
        if(!in_array($action,['prepare','sign'],true)||($action==='prepare'&&$argc!==12)||($action==='sign'&&($argc!==15||$argv[14]!=='--confirm-one-supervised-device')))throw new RuntimeException('prepare INITIAL PUBLIC PAYLOAD CANDIDATE SIGNED ACCEPTANCE PINS PINS_SHA CUSTOMER_DEVICE_REF NEW_PLAN; sign INITIAL PUBLIC PAYLOAD CANDIDATE SIGNED ACCEPTANCE PINS PINS_SHA PLAN PLAN_SHA KEYS NEW_RECORD --confirm-one-supervised-device');
        $pinsRaw=PosUpdateTrust::read($argv[8],65536);
        if(hash('sha256',$pinsRaw)!==strtolower($argv[9]))throw new RuntimeException('Independent delivery pins document digest mismatch.');
        $pins=PosUpdateTrust::decodeCanonical($pinsRaw,65536);
        $facts=PosStableDeliveryDecision::facts($argv[2],$argv[3],$argv[4],$argv[5],$argv[6],$argv[7],$pins,$now);
        if($action==='prepare'){
            $p=PosStableDeliveryDecision::plan($facts,$argv[10],$now);$raw=PosUpdateTrust::canonical($p);
            $f=fopen($argv[11],'xb');if(!$f)throw new RuntimeException('Never overwrite decision plan.');
            try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f))throw new RuntimeException('Cannot persist exact plan.');}finally{fclose($f);}
            $proof=['state'=>'supervised_customer_delivery_plan_prepared','plan_sha256'=>hash('sha256',$raw),'plan'=>$p,'approved_for_one_supervised_install'=>false];
        }else{
            $passes=[];
            try{
                $raw=PosUpdateTrust::read($argv[10],1048576);
                PosStableDeliveryDecision::checkPlan($raw,$argv[11],$facts,$now);
                foreach(['reviewer','owner'] as $role){
                    $line=fgets(STDIN,132);if($line===false||!str_ends_with($line,"\n"))throw new RuntimeException('Exact local role passphrase required.');
                    $passes[$role]=rtrim($line,"\r\n");
                }
                if(fgets(STDIN)!==false)throw new RuntimeException('Unexpected signing input.');
                $proof=PosStableDeliveryDecision::sign($raw,$argv[11],$facts,$argv[3],$argv[12],$argv[13],$passes,$now);
            }finally{foreach($passes as &$pass)if(is_string($pass)&&function_exists('sodium_memzero'))sodium_memzero($pass);}
        }
    }
    echo json_encode($proof,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Supervised delivery decision rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid reviewed material.').PHP_EOL);exit(1);}
