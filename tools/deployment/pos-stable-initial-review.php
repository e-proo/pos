<?php

declare(strict_types=1);
require __DIR__.'/PosStableInitialReview.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
function firstWrite(string $path,string $raw):void{
    if(file_exists($path)||is_link($path))throw new RuntimeException('Never overwrite initial review plan.');
    $f=fopen($path,'xb');if(!$f)throw new RuntimeException('Cannot create new initial review plan.');
    try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f))throw new RuntimeException('Cannot persist initial review plan.');}
    finally{fclose($f);}
}
try{
    $action=$argv[1]??'';$now=time();$fixture=end($argv)==='--synthetic-hosted-ci-fixture';
    if($fixture){if(getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('Synthetic fixture only on hosted CI.');array_pop($argv);$argc--;}
    switch($action){
        case 'prepare':
            if($argc!==8)throw new RuntimeException('prepare INPUT_DIRECTORY PUBLIC_CUSTODY_DIRECTORY INDEPENDENT_ROOT_SHA256 INDEPENDENT_CUSTODY_RECEIPT_SHA256 INDEPENDENT_EVIDENCE_SHA256 NEW_PLAN');
            $plan=PosStableInitialReview::prepare($argv[2],$argv[3],$argv[4],$argv[5],$argv[6],$now,$fixture);
            $raw=PosUpdateTrust::canonical($plan);firstWrite($argv[7],$raw);
            $result=['state'=>'owner_stable_initial_review_plan_prepared','plan_sha256'=>hash('sha256',$raw),'plan'=>$plan,'commercial_approved'=>false,'publication_authorized'=>false];
            break;
        case 'inspect':
            if($argc!==6)throw new RuntimeException('inspect PLAN INDEPENDENT_PLAN_SHA256 INPUT_DIRECTORY PUBLIC_CUSTODY_DIRECTORY');
            $plan=PosStableInitialReview::verifyPlan(PosUpdateTrust::read($argv[2],1048576),$argv[3],$argv[4],$argv[5],$now,$fixture);
            $result=['state'=>'owner_stable_initial_review_plan_verified','plan_sha256'=>$argv[3],'plan'=>$plan,'commercial_approved'=>false,'publication_authorized'=>false];
            break;
        case 'sign':
            if($argc!==9||$argv[8]!=='--confirm-owner-local-initial-test-only')throw new RuntimeException('sign PLAN INDEPENDENT_PLAN_SHA256 INPUT_DIRECTORY PUBLIC_CUSTODY_DIRECTORY KEY_DIRECTORY NEW_OUTPUT --confirm-owner-local-initial-test-only');
            $raw=PosUpdateTrust::read($argv[2],1048576);
            PosStableInitialReview::verifyPlan($raw,$argv[3],$argv[4],$argv[5],$now,$fixture);
            $passes=[];
            try{
                foreach(['reviewer','owner','app-publisher','package','catalog'] as $role){
                    $line=fgets(STDIN,132);if($line===false||!str_ends_with($line,"\n"))throw new RuntimeException('Exact local role passphrase input required.');
                    $passes[$role]=rtrim($line,"\r\n");
                    if(function_exists('sodium_memzero'))sodium_memzero($line);
                }
                if(fgets(STDIN)!==false)throw new RuntimeException('Unexpected additional signing input.');
                $result=PosStableInitialReview::sign($raw,$argv[3],$argv[4],$argv[5],$argv[6],$argv[7],$passes,$now,$fixture);
            }finally{foreach($passes as &$pass){if(is_string($pass)&&function_exists('sodium_memzero'))sodium_memzero($pass);}unset($pass,$passes);}
            break;
        default:throw new RuntimeException('Use prepare, inspect or sign for owner-workstation local initial candidate only.');
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
}catch(Throwable $e){
    fwrite(STDERR,'Local first-install review rejected: '.($e instanceof RuntimeException?$e->getMessage():'invalid review material.').PHP_EOL);exit(1);
}
