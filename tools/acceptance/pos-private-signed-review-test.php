<?php
declare(strict_types=1);
// Run only in disposable copied deployment directory with ephemeral fixture keys.
if(!in_array($argc,[7,8],true))throw new RuntimeException('Scope, copied review directory, prior outer zip, prior inner dir, candidate outer zip, candidate inner dir required.');
[$script,$scopeFile,$reviewDir,$priorZip,$priorDir,$candidateZip,$candidateDir]=$argv;
if(!str_starts_with(realpath($reviewDir)?:'','/tmp/pos85-review-fixture-')||file_exists($reviewDir.'/pos-private-app-reviewed-context.json'))throw new RuntimeException('Fresh isolated review directory required.');
require $reviewDir.'/PosPublisherReview.php';
$s=json_decode(file_get_contents($scopeFile),true,32,JSON_THROW_ON_ERROR);
$now=time();$schema=20261231020000;$schemaMode=$s['profile']==='private-app-schema';$target=$schemaMode?(int)max(array_map(fn($m)=>substr(basename($m['path']),0,14),$s['schema_migrations'])):$schema;
function pkg(string $zip,string $dir,int $schema):array{$m=PosRelease::inspectUnsignedApplication($dir.'/release.zip',$dir.'/manifest.json');return ['commit'=>$m['commit'],'sequence'=>$m['sequence'],'schema'=>$schema,'archive_sha256'=>$m['archive_sha256'],'manifest_sha256'=>hash_file('sha256',$dir.'/manifest.json'),'artifact_sha256'=>hash_file('sha256',$zip)];}
$old=pkg($priorZip,$priorDir,$schema);$new=pkg($candidateZip,$candidateDir,$target);
$harness=$new['commit'];$branch='pos/development';
$context=['format'=>1,'kind'=>'pos-private-app-reviewed-context','base'=>$old,'candidate'=>$new,'harness_commit'=>$harness,'harness_branch'=>$branch,'approved_scope_sha256'=>hash('sha256',PosUpdateTrust::canonical($s)),'approved_policy_commit'=>$s['policy_overlay']['commit']??str_repeat('e',40)];
$proof=['base_commit'=>$old['commit'],'head_commit'=>$new['commit'],'prior_archive_sha256'=>$old['archive_sha256'],'prior_manifest_sha256'=>$old['manifest_sha256'],'candidate_archive_sha256'=>$new['archive_sha256'],'candidate_manifest_sha256'=>$new['manifest_sha256'],'schema'=>$schema,'runtime'=>$s['runtime'],'open_shift_refused'=>true,'backup_verified'=>true,'no_migration'=>true,'protected_tables_verified'=>true,'runtime_unchanged'=>true,'post_update_sale_and_stock_verified'=>true];
if($schemaMode){unset($proof['schema'],$proof['no_migration']);$proof+=['schema_from'=>$schema,'schema_to'=>$target,'schema_migrations'=>$s['schema_migrations'],'migration_executed'=>true,'old_database_unchanged'=>true,'precommit_rollback_verified'=>true];}
$jobs=[];foreach(array_merge(['scope-route / route'],$s['required_jobs'],array_map(fn($p)=>'browser-regression ('.$p.')',$s['browser_tests'])) as $i=>$name)$jobs[]=['id'=>$i+1,'name'=>$name,'conclusion'=>'success'];
$art=fn($name,$id)=>['name'=>$name,'id'=>$id,'run_id'=>100,'sha256'=>str_repeat('b',64),'bytes'=>100,'expires_at'=>$now+1000];
$oldRecord=$old+['artifact'=>['commit'=>$old['commit'],'id'=>12,'run_id'=>11,'sha256'=>$old['artifact_sha256'],'bytes'=>filesize($priorZip)]];
$newRecord=$new+['artifact'=>['commit'=>$new['commit'],'id'=>14,'run_id'=>13,'sha256'=>$new['artifact_sha256'],'bytes'=>filesize($candidateZip)]];
$scoped=['format'=>1,'kind'=>'pos-private-app-rehearsal-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$new['commit'],'verified_at'=>$now,'release_authorized'=>false,'base'=>$oldRecord,'candidate'=>$newRecord,'scope'=>$s,'scope_sha256'=>$context['approved_scope_sha256'],'native'=>['path'=>'.github/workflows/pos-private-app-candidate.yml','harness_commit'=>$harness,'harness_branch'=>$branch,'run_id'=>100,'attempt'=>1,'jobs'=>$jobs,'scope_artifact'=>$art('pos-private-rehearsal-scope',101),'proof_artifact'=>$art('pos-private-rehearsal-fast-proof',102),'pair_artifact'=>$art('pos-private-rehearsal-pair',103)],'proof'=>$proof];
$ci=['format'=>2,'kind'=>'pos-ci-evidence','repository'=>'e-proo/pos','branch'=>'pos/development','commit'=>$new['commit'],'verified_at'=>$now,'artifact'=>['id'=>14,'run_id'=>13,'name'=>'pos-unsigned-candidate-'.$new['commit'],'sha256'=>$new['artifact_sha256'],'bytes'=>filesize($candidateZip),'expires_at'=>$now+1000],'scoped'=>$scoped];
$r=openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);$o=openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
$rp=openssl_pkey_get_details($r)['key'];$op=openssl_pkey_get_details($o)['key'];$ri=PosUpdateTrust::publicKeyId($rp);$oi=PosUpdateTrust::publicKeyId($op);
$dec=['format'=>1,'kind'=>'pos-owner-decision','source_commit'=>$new['commit'],'domain'=>'beta','root_version'=>1,'issued_at'=>$now,'expires_at'=>$now+900,'visibility'=>'private','rollout'=>['mode'=>'pilot','customers'=>['stg-pilot-fbb0a9a3055a464a']],'beta_acceptance_sha256'=>null,'ci_sha256'=>'','archive_sha256'=>$new['archive_sha256'],'file_manifest_sha256'=>$new['manifest_sha256'],'build_evidence_sha256'=>hash_file('sha256',$candidateDir.'/build-evidence.json'),'sbom_sha256'=>hash_file('sha256',$candidateDir.'/sbom.cdx.json'),'notes'=>'Disposable test only, no production signing or publication.','compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'3.3.2','manager_max'=>'3.3.2','runtime_min'=>$s['runtime'],'runtime_max'=>$s['runtime'],'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$target,'migration'=>$schemaMode?'schema':'none','from_sequence_min'=>$old['sequence'],'from_sequence_max'=>$old['sequence']]];
$count=0;
function ok(callable $f,string $label):void{global $count;$f();$count++;echo "PASS $label\n";}
function deny(callable $f,string $label):void{global $count;try{$f();}catch(RuntimeException $e){$count++;echo "PASS reject $label\n";return;}throw new RuntimeException("Accepted $label");}
$authorize=function(array $ci,array $decision,?string $beta=null)use($r,$o,$rp,$op,$ri,$oi,$candidateZip,$candidateDir,$now){$signed=PosPublisherReview::sign($ci,$r);$decision['ci_sha256']=hash('sha256',$signed);return PosPublisherReview::authorize($signed,PosPublisherReview::sign($decision,$o),$beta,$rp,$ri,$op,$oi,$candidateZip,$candidateDir,$now);};
deny(fn()=>$authorize($ci,$dec),'unprovisioned new policy');
file_put_contents($reviewDir.'/pos-private-app-reviewed-context.json',PosUpdateTrust::canonical($context));
$beta=$authorize($ci,$dec);
ok(fn()=>($beta['scope_profile']==='private-app-v2'&&$beta['package']['archive_sha256']===$new['archive_sha256'])?:throw new RuntimeException('Wrong package'),'signed scoped Beta exact archive');
$d=$dec;$d['visibility']='public';deny(fn()=>$authorize($ci,$d),'signed public scope');
$d=$dec;$d['compatibility']['migration']='additive';deny(fn()=>$authorize($ci,$d),'signed migration');
if($schemaMode){$d=$dec;$d['compatibility']['migration']='none';deny(fn()=>$authorize($ci,$d),'schema downgrade to fast');$b=$ci;$b['scoped']['proof']['precommit_rollback_verified']=false;deny(fn()=>$authorize($b,$dec),'schema rollback evidence missing');}
$b=$ci;$b['scoped']['native']['jobs'][0]['conclusion']='skipped';deny(fn()=>$authorize($b,$dec),'signed skipped job');
$d=$dec;$d['domain']='stable';$d['rollout']['customers']=['cashier-7050-01'];deny(fn()=>$authorize($ci,$d),'Stable without Beta acceptance');
$raw=PosPublisherReview::sign($ci,$r);
$accept=['format'=>1,'kind'=>'pos-beta-acceptance','source_commit'=>$new['commit'],'archive_sha256'=>$new['archive_sha256'],'artifact_sha256'=>$new['artifact_sha256'],'beta_release_id'=>$beta['package']['release_id'],'ci_sha256'=>hash('sha256',$raw),'accepted_at'=>$now,'result_sha256'=>str_repeat('f',64)];
$bp=PosPublisherReview::sign($accept,$o);$d['beta_acceptance_sha256']=hash('sha256',$bp);
$stable=$authorize($ci,$d,$bp);
ok(fn()=>($stable['package']['archive_sha256']===$beta['package']['archive_sha256']&&$stable['scope_profile']==='private-app-v2')?:throw new RuntimeException('Wrong Stable'),'signed exact Beta to one-seat Stable transition');
deny(fn()=>PosPublisherReview::expansion($stable,'','',$oi,'','','','','','',$now),'all-scope expansion');
if($argc===8){
    $output=$argv[7];if(!is_dir($output)||!str_starts_with(realpath($output)?:'','/tmp/pos85-review-fixture-')||array_diff(scandir($output)?:[],['.','..']))throw new RuntimeException('Fresh isolated output only.');
    $write=fn($name,$raw)=>file_put_contents($output.'/'.$name,$raw);
    $write('pos-private-app-reviewed-context.json',PosUpdateTrust::canonical($context));
    $write('review.pem',$rp);$write('owner.pem',$op);$write('ci.json',$raw);$write('beta-proof.json',$bp);
    foreach(['beta'=>$beta,'stable'=>$stable] as $channel=>$v){
        $rootKeys=[openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])];
        if($channel==='stable')$rootKeys[]=openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $catalogKey=openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);$packageKey=openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $keyId=fn($k)=>PosUpdateTrust::publicKeyId(openssl_pkey_get_details($k)['key']);
        $public=fn($k)=>openssl_pkey_get_details($k)['key'];
        $all=array_merge($rootKeys,[$catalogKey,$packageKey]);
        $root=['format'=>1,'kind'=>'root','product'=>'pos','domain'=>$channel,'version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'keys'=>array_map(fn($k)=>['id'=>$keyId($k),'pem'=>$public($k)],$all),'roles'=>['root'=>['keyids'=>array_map($keyId,$rootKeys),'threshold'=>count($rootKeys)],'catalog'=>['keyids'=>[$keyId($catalogKey)],'threshold'=>1],'package'=>['keyids'=>[$keyId($packageKey)],'threshold'=>1]]];
        $rootRaw=null;foreach($rootKeys as $k)$rootRaw=PosUpdateTrust::sign($root,$k,$rootRaw);
        $pkg=PosUpdateTrust::sign($v['package'],$packageKey);
        $cat=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>$channel,'version'=>1,'root_version'=>1,'issued_at'=>$now-1,'expires_at'=>$now+800,'packages'=>[PosApplicationPackage::catalogEntry($pkg)]],$catalogKey);
        $decision=$channel==='beta'?$dec:$d;$decision['ci_sha256']=hash('sha256',$raw);
        $write($channel.'-root.json',$rootRaw);$write($channel.'-package.json',$pkg);$write($channel.'-catalog.json',$cat);$write($channel.'-decision.json',PosPublisherReview::sign($decision,$o));
    }
    $write('pins.json',json_encode(['now'=>$now,'review_pin'=>$ri,'owner_pin'=>$oi,'beta_root_pin'=>hash_file('sha256',$output.'/beta-root.json'),'stable_root_pin'=>hash_file('sha256',$output.'/stable-root.json')],JSON_THROW_ON_ERROR));
    copy($candidateZip,$output.'/artifact.zip');foreach(['release.zip','manifest.json','build-evidence.json','sbom.cdx.json'] as $name)copy($candidateDir.'/'.$name,$output.'/'.$name);
}
unlink($reviewDir.'/pos-private-app-reviewed-context.json');
echo "Total $count passed with ephemeral keys, never publication evidence.\n";
