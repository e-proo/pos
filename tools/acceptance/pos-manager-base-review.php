<?php

declare(strict_types=1);
require __DIR__.'/pos-manager-release.php';
require dirname(__DIR__).'/deployment/PosManagerBaseReview.php';
$start=$n;
$base=PosManagerRelease::inspect($d1.'/release.zip',$d1.'/manifest.json');
$pkgRaw=file_get_contents($d1.'/package.json');$pkg=PosUpdateTrust::payload($pkgRaw);$catRaw=file_get_contents($d1.'/catalog.json');
$reviewer=fkey();$owner=fkey();$candidate=str_repeat('d',40);
$ci=['format'=>1,'kind'=>'pos-manager-base-ci','verified_at'=>$now-5,'native_run_id'=>1,'native_job_id'=>2,'foundation_run_id'=>3,'native_conclusion'=>'success','foundation_conclusion'=>'success','base_origin'=>'approved_release',
    'repository'=>'e-proo/pos','branch'=>'pos/development','source_commit'=>$base['commit'],'version'=>$base['version'],'sequence'=>$base['sequence'],'release_id'=>$base['id'],'manifest_sha256'=>$pkg['file_manifest_sha256'],'archive_sha256'=>$pkg['archive_sha256'],'root_sha256'=>$anchor,'domain'=>'beta','envelope_sha256'=>hash('sha256',$pkgRaw),'catalog_sha256'=>hash('sha256',$catRaw),'approval_sha256'=>$pkg['approval_sha256'],'bootstrap_sha256'=>str_repeat('6',64),'bootstrap_archive_sha256'=>str_repeat('8',64),
    'checks'=>array_fill_keys(['approved_release_artifact','installed_manifest_and_archive','verified_protected_pointer','actual_native_service_and_http','fixed_bootstrap_verified','not_same_source_fixture'],true)];
$ciRaw=PosPublisherReview::sign($ci,$reviewer);
$decision=['format'=>1,'kind'=>'pos-manager-base-owner','ci_sha256'=>hash('sha256',$ciRaw),'candidate_commit'=>$candidate,'candidate_version'=>'2.0.0','candidate_sequence'=>2,'issued_at'=>$now-1,'expires_at'=>$now+3600];
$decisionRaw=PosPublisherReview::sign($decision,$owner);
function baseReview(string $ciRaw,string $decisionRaw,?string $pin=null,?string $commit=null,?string $version=null,int $seq=2):array{
    global $d1,$root,$anchor,$reviewer,$owner,$candidate,$now;
    return PosManagerBaseReview::verify($d1,$root,$pin??$anchor,'beta',$ciRaw,$decisionRaw,fPem($reviewer),kid($reviewer),fPem($owner),kid($owner),$commit??$candidate,$version??'2.0.0',$seq,$now);
}
$r1=baseReview($ciRaw,$decisionRaw);
check($r1['state']==='verified_base_input'&&$r1['base_sequence']===1&&$r1['candidate_sequence']===2&&$r1['native_candidate_accepted']===false,'exact independently adopted initial installed base; not candidate acceptance');
deny(fn()=>baseReview($ciRaw,$decisionRaw,str_repeat('0',64)),'untrusted root refused');
deny(fn()=>baseReview($ciRaw,$decisionRaw,null,$base['commit']),'same source candidate refused');
deny(fn()=>baseReview($ciRaw,$decisionRaw,null,null,'1.0.0'),'same manager version refused');
deny(fn()=>baseReview($ciRaw,$decisionRaw,null,null,'3.0.0',3),'skipped preceding sequence refused');
deny(fn()=>baseReview($ciRaw,PosPublisherReview::sign($decision,$reviewer)),'CI key cannot approve candidate');
$wrong=$decision;$wrong['candidate_commit']=str_repeat('e',40);deny(fn()=>baseReview($ciRaw,PosPublisherReview::sign($wrong,$owner)),'owner must bind exact tested candidate request');
$wrong=$decision;$wrong['expires_at']=$now-1;deny(fn()=>baseReview($ciRaw,PosPublisherReview::sign($wrong,$owner)),'expired owner review refused');
function changedCi(array $patch):array{
    global $ci,$decision,$reviewer,$owner;
    $raw=PosPublisherReview::sign(array_replace($ci,$patch),$reviewer);
    return [$raw,PosPublisherReview::sign(array_replace($decision,['ci_sha256'=>hash('sha256',$raw)]),$owner)];
}
[$c,$d]=changedCi(['base_origin'=>'lab_fixture']);deny(fn()=>baseReview($c,$d),'same-source fixture cannot be an approved baseline');
[$c,$d]=changedCi(['native_conclusion'=>'failure']);deny(fn()=>baseReview($c,$d),'native failure denied');
[$c,$d]=changedCi(['bootstrap_sha256'=>'unverified']);deny(fn()=>baseReview($c,$d),'unverified fixed bootstrap identity denied');
[$c,$d]=changedCi(['checks'=>array_replace($ci['checks'],['fixed_bootstrap_verified'=>false])]);deny(fn()=>baseReview($c,$d),'missing actual fixed bootstrap proof denied');

[$c,$d]=changedCi(['catalog_sha256'=>str_repeat('0',64)]);deny(fn()=>baseReview($c,$d),'catalog substitution refused even with new review and owner signatures');
[$c,$d]=changedCi(['checks'=>array_replace($ci['checks'],['verified_protected_pointer'=>false])]);deny(fn()=>baseReview($c,$d),'failed base pointer proof denied');
$raw=file_get_contents($d1.'/release.zip');put($d1.'/release.zip',str_repeat('x',strlen($raw)));deny(fn()=>baseReview($ciRaw,$decisionRaw),'tampered prior archive denied');put($d1.'/release.zip',$raw);
check(baseReview($ciRaw,$decisionRaw)===$r1,'repeated verification deterministic and read only');
// Real CLI with independent public inputs, no private key argument.
$f=$r.'/base-review-input';mkdir($f);
foreach(['root'=>$root,'ci'=>$ciRaw,'owner'=>$decisionRaw,'reviewer.pem'=>fPem($reviewer),'owner.pem'=>fPem($owner)] as $file=>$raw)put($f.'/'.$file,$raw);
$php=getenv('POS_TEST_PHP')?:PHP_BINARY;$cli=dirname(__DIR__).'/deployment/pos-manager-base-review.php';
$cmd=[$php,$cli,$d1,$f.'/root',$anchor,'beta',$f.'/ci',$f.'/owner',$f.'/reviewer.pem',kid($reviewer),$f.'/owner.pem',kid($owner),$candidate,'2.0.0','2'];
$proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
fclose($pipes[0]);$json=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($proc);
check($exit===0&&$err===''&&json_decode($json,true)===json_decode(can($r1),true),'fixed CLI baseline preflight with public verification material');
echo 'Manager baseline review: '.($n-$start).' additional checks passed.'.PHP_EOL;
