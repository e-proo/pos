<?php

declare(strict_types=1);
require __DIR__.'/PosWindowsLanConfig.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try{
    $request=json_decode(stream_get_contents(STDIN,32768),true,8,JSON_THROW_ON_ERROR);
    if(PHP_OS_FAMILY!=='Windows'||!is_array($request))throw new RuntimeException('Native Windows candidate required.');
    $root=realpath($request['root']??'')?:throw new RuntimeException('Installation missing.');
    $state=json_decode(file_get_contents($root.'/control/installed.json'),true,16,JSON_THROW_ON_ERROR);
    if(($state['state']??null)!=='ready_local_only')throw new RuntimeException('Expected local-only installation.');
    $http=parse_url($state['url'],PHP_URL_PORT);
    if(!is_int($http))throw new RuntimeException('Invalid installed URL.');
    $ip=$request['ip'];$prefix=$request['prefix'];$port=$request['port'];$fingerprint=$request['ca_fingerprint'];
    $certificate=PosLanCertificate::verify($root.'/config/tls/active/ca.pem',$root.'/config/tls/active/server.pem',$root.'/config/tls/active/server-key.pem',$ip,$fingerprint);
    $apache=PosWindowsLanConfig::apache($root,$state['release'],$http,$port,$ip,$prefix,file_get_contents($root.'/config/apache/httpd.conf'));
    $env=PosWindowsLanConfig::environment(file_get_contents($root.'/config/app/.env'),$ip,$port);
    $candidate=$root.'/control/lan-candidate-'.bin2hex(random_bytes(12));
    if(!mkdir($candidate,0700))throw new RuntimeException('Cannot create isolated LAN candidate.');
    foreach(['httpd.conf'=>$apache,'.env'=>$env] as $name=>$data){$f=fopen($candidate.'/'.$name,'xb');if(!$f)throw new RuntimeException('Cannot create candidate configuration.');try{if(fwrite($f,$data)!==strlen($data)||!fflush($f))throw new RuntimeException('Cannot persist candidate configuration.');}finally{fclose($f);}}
    echo json_encode(['candidate'=>$candidate,'cidr'=>PosWindowsLanConfig::subnet($ip,$prefix),'lan_url'=>"https://$ip:$port/",'local_url'=>"https://127.0.0.1:$port/",'certificate'=>$certificate],JSON_THROW_ON_ERROR),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'POS LAN candidate: '.$e->getMessage().PHP_EOL);exit(1);}
