<?php

declare(strict_types=1);
require __DIR__.'/PosLanCertificate.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try{
    if(count($argv)!==4)throw new InvalidArgumentException('probe HTTPS_URL TRUSTED_CA_PEM EXPECTED_CA_SHA256');
    [, $url,$caPath,$fingerprint]=$argv;
    $u=parse_url($url);$host=$u['host']??'';$port=$u['port']??0;
    if(($u['scheme']??'')!=='https'||($host!=='127.0.0.1'&&!PosLanCertificate::privateIp($host))||$port<1024||$port>65535||(isset($u['user'])||isset($u['pass']))||($u['path']??'')!=='/login'||isset($u['query'])||isset($u['fragment']))throw new RuntimeException('Probe requires an approved local HTTPS login URL.');
    if(!is_file($caPath)||is_link($caPath)||filesize($caPath)>65536||!preg_match('/\A[a-fA-F0-9]{64}\z/D',$fingerprint))throw new RuntimeException('CA material is missing or invalid.');
    $ca=openssl_x509_read(file_get_contents($caPath));
    if($ca===false||!hash_equals(strtolower($fingerprint),openssl_x509_fingerprint($ca,'sha256')))throw new RuntimeException('Trusted CA fingerprint mismatch.');
    $cookies=[];$curl=curl_init($url);
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CAINFO=>$caPath,CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_PROXY=>'',CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$cookies):int{if(str_starts_with(strtolower($line),'set-cookie:'))$cookies[]=trim($line);return strlen($line);}]);
    $body=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);$tls=curl_getinfo($curl,CURLINFO_SSL_VERIFYRESULT);curl_close($curl);
    if($body===false||$status!==200||$tls!==0||!str_contains($body,'login-form'))throw new RuntimeException('Verified HTTPS login request did not succeed.');
    if(!$cookies)throw new RuntimeException('No application cookies present in HTTPS readiness response.');
    foreach($cookies as $cookie)if(!preg_match('/;\s*secure(?:;|$)/i',$cookie)||!preg_match('/;\s*httponly(?:;|$)/i',$cookie)||!preg_match('/;\s*samesite\s*=\s*(?:lax|strict)(?:;|$)/i',$cookie))throw new RuntimeException('An application cookie lacks Secure, HttpOnly or SameSite protection.');
    echo json_encode(['verified'=>true,'http_status'=>$status,'cookie_count'=>count($cookies),'secure_cookies'=>true],JSON_THROW_ON_ERROR),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'POS HTTPS probe failed: '.$e->getMessage().PHP_EOL);exit(1);}
