<?php
declare(strict_types=1);
require_once __DIR__.'/PosUpdateTrust.php';

/**
 * Independent scoped evidence interpreter (POS-85 rehearsal).
 * Not enabled in PosPublisherReview or the production publisher yet.
 * A reviewed operator must independently establish the signed installed base
 * and pin this policy plus the hosted harness before authorizing publication.
 */
final class PosPrivateAppReview
{
    private const RUNTIME=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];
    private const JOBS=['scope-plan','candidate-build','application-regression','native-fast-update','review-exact-candidate'];
    private const NATIVE_PROOFS=['open_shift_refused','backup_verified','no_migration','protected_tables_verified','runtime_unchanged','post_update_sale_and_stock_verified'];
    private const SCHEMA_PROOFS=['open_shift_refused','backup_verified','migration_executed','protected_tables_verified','runtime_unchanged','old_database_unchanged','precommit_rollback_verified','post_update_sale_and_stock_verified'];
    private static function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
    private static function hex(mixed $v,int $len=64):bool{return is_string($v)&&strlen($v)===$len&&preg_match('/\A[a-f0-9]+\z/D',$v)===1;}
    private static function positive(mixed $v):bool{return is_int($v)&&$v>0;}
    private static function sorted(array $a):array{$a=array_values(array_unique($a));sort($a,SORT_STRING);return $a;}
    private static function same(array $a,array $b):bool{return PosUpdateTrust::canonical($a)===PosUpdateTrust::canonical($b);}
    public static function scope(array $s):array
    {
        $policy=json_decode(PosUpdateTrust::read(__DIR__.'/pos-private-app-scope-policy.json',65536),true,32,JSON_THROW_ON_ERROR);
        $paths=$s['paths']??null;$base=$s['base']??null;$head=$s['head']??null;
        self::check(self::hex($base,40)&&self::hex($head,40)&&$base!==$head&&is_array($paths)&&array_is_list($paths)&&count($paths)>0&&count($paths)<=500,'Incomplete scoped source inventory.');
        $groups=[];$source=[];$tests=[];$marker=false;$schemaMigrations=[];
        foreach($paths as $path){
            self::check(is_string($path)&&strlen($path)<=500&&!preg_match('/[\x00-\x1f\x7f\\\\]/',$path)&&!array_intersect(explode('/',$path),['','.','..']),'Unsafe source path.');
            if($path===$policy['marker']){$marker=true;continue;}
            if(isset($policy['schema_migrations'][$path])){
                $reviewed=$policy['schema_migrations'][$path];
                self::check(self::hex($reviewed['sha256']??null)&&preg_match('~^app/Database/Migrations/[0-9]{14}_[A-Za-z0-9_]+\.php$~D',$path)===1,'Unreviewed migration identity.');
                $schemaMigrations[]=['path'=>$path,'sha256'=>$reviewed['sha256']];
                $source[]=$path;$groups=array_merge($groups,$reviewed['groups']);continue;
            }
            self::check(preg_match('~'.$policy['protected_pattern'].'~i',$path)===0,'Protected source path requires full acceptance.');
            if(isset($policy['static_tests'][$path])){$tests[]=$path;$groups=array_merge($groups,$policy['static_tests'][$path]);continue;}
            $matches=[];
            foreach($policy['source_rules'] as $r)if(preg_match('~'.$r['pattern'].'~',$path)===1)$matches[]=$r;
            self::check(count($matches)===1,'Unclassified source path requires full acceptance.');
            $source[]=$path;$groups=array_merge($groups,$matches[0]['groups']);
        }
        self::check($marker&&$source!==[]&&$paths===self::sorted($paths),'Missing application changes or noncanonical scope.');
        $logic=false;$cssOnly=$tests===[];
        foreach($source as $p){if(preg_match('~^app/(?:Controllers|Models|Libraries|Helpers)/|^public/js/~',$p))$logic=true;if(!str_ends_with($p,'.css'))$cssOnly=false;}
        $groups=self::sorted($groups);$php=[];$browser=[];$static=[];
        foreach($groups as $g){$php=array_merge($php,$policy['groups'][$g]['php']);$browser=array_merge($browser,$policy['groups'][$g]['browser']);}
        foreach($groups as $g)$static=array_merge($static,$policy['group_static_tests'][$g]??[]);
        foreach($tests as $test)if(str_ends_with($test,'-contract.py')||str_ends_with($test,'.mjs'))$static[]=$test;
        $expected=['format'=>1,'policy'=>'private-app-v1-draft','profile'=>$schemaMigrations!==[]?'private-app-schema':($logic?'private-app-business':'private-app-presentation'),'base'=>$base,'head'=>$head,
            'path_inventory_sha256'=>hash('sha256',json_encode($paths,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)),
            'paths'=>$paths,'groups'=>$groups,'runtime'=>self::RUNTIME,'database_matrix'=>[['php'=>'8.4','database'=>'mariadb:11.8.9']],
            'php_tests'=>$cssOnly?[]:self::sorted($php),'browser_tests'=>self::sorted($browser),'static_tests'=>self::sorted($static),'changed_tests'=>self::sorted($tests),
            'required_jobs'=>self::JOBS,'release_authorized'=>false];
        if($schemaMigrations!==[]){self::check(count($schemaMigrations)===count($policy['schema_migrations']),'Incomplete reviewed migration chain.');$expected['schema_migrations']=$schemaMigrations;}
        if(isset($s['policy_overlay'])){
            $o=$s['policy_overlay'];$p=$o['paths']??null;
            self::check(is_array($o)&&self::hex($o['commit']??null,40)&&$o['commit']!==$base&&$o['commit']!==$head&&is_array($p)&&array_is_list($p)&&count($p)>0&&count($p)<=150&&$p===self::sorted($p)&&!array_intersect($p,$paths),'Invalid separately reviewed policy overlay.');
            foreach($p as $path){$matched=false;foreach($policy['overlay_rules'] as $r)if(is_string($path)&&preg_match('~'.$r.'~',$path)===1)$matched=true;self::check($matched,'Policy overlay contains unreviewed source.');}
            $expected['policy_overlay']=['commit'=>$o['commit'],'paths'=>$p,'path_inventory_sha256'=>hash('sha256',json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE))];
        }
        self::check(self::same($expected,$s),'Independent scope reconstruction differs.');
        return $expected;
    }
    public static function evidence(array $e,array $acceptedBase,array $candidate,string $harnessCommit,string $harnessBranch,int $now):void
    {
        // $acceptedBase must be derived from separately verified signed receipt and actual
        // installed manifest by the caller; it is not taken from the evidence.
        self::check(($e['format']??null)===1&&($e['kind']??null)==='pos-private-app-rehearsal-evidence'&&($e['repository']??null)==='e-proo/pos'&&($e['branch']??null)==='pos/development'&&($e['release_authorized']??null)===false&&is_int($e['verified_at']??null)&&$e['verified_at']<=$now+60&&$e['verified_at']>=$now-172800,'Unrecognized or stale scoped evidence.');
        $s=self::scope($e['scope']??[]);self::check(($e['scope_sha256']??null)===hash('sha256',PosUpdateTrust::canonical($s)),'Scope digest differs.');
        foreach([['base',$acceptedBase,$s['base']],['candidate',$candidate,$s['head']]] as [$field,$trusted,$commit]){
            $a=$e[$field]??[];
            self::check(($trusted['commit']??null)===$commit&&($a['commit']??null)===$commit&&self::hex($trusted['artifact_sha256']??null)&&self::hex($trusted['archive_sha256']??null)&&self::hex($trusted['manifest_sha256']??null)&&self::positive($trusted['sequence']??null)&&self::positive($trusted['schema']??null),'Missing reviewed package baseline.');
            foreach(['artifact_sha256','archive_sha256','manifest_sha256','sequence','schema'] as $key)self::check(($a[$key]??null)===$trusted[$key],'Scoped package binding differs.');
            self::check(($a['artifact']['sha256']??null)===$trusted['artifact_sha256']&&($a['artifact']['commit']??null)===$commit&&self::positive($a['artifact']['id']??null)&&self::positive($a['artifact']['run_id']??null)&&self::positive($a['artifact']['bytes']??null),'Scoped build artifact identity differs.');
        }
        $schemaMode=$s['profile']==='private-app-schema';
        $target=$acceptedBase['schema'];
        if($schemaMode){
            foreach($s['schema_migrations'] as $step){
                preg_match('~^app/Database/Migrations/(\d{14})_~',$step['path'],$m);
                $version=(int)($m[1]??0);self::check($version>$acceptedBase['schema'],'Schema step is not an addition after installed base.');
                $target=max($target,$version);
            }
        }
        self::check(($e['commit']??null)===$candidate['commit']&&$candidate['sequence']===$acceptedBase['sequence']+1&&$candidate['schema']===$target&&(!$schemaMode||$target>$acceptedBase['schema']),'Candidate schema or next sequence differs from reviewed scope.');
        $native=$e['native']??[];$run=$native['run_id']??null;
        self::check(self::hex($harnessCommit,40)&&preg_match('~^pos/(?:development|fast-rehearsal-[0-9]+)$~',$harnessBranch)===1&&($native['path']??null)===($harnessBranch==='pos/development'?'.github/workflows/pos-private-app-candidate.yml':'.github/workflows/pos-private-app-rehearsal.yml')&&($harnessBranch!=='pos/development'||$harnessCommit===$s['head'])&&($native['harness_commit']??null)===$harnessCommit&&($native['harness_branch']??null)===$harnessBranch&&self::positive($run)&&self::positive($native['attempt']??null),'Unreviewed exact harness identity.');
        $expected=array_merge($harnessBranch==='pos/development'?['scope-route / route']:[],self::JOBS,array_map(fn($p)=>'browser-regression ('.$p.')',$s['browser_tests']));
        $actual=[];$ids=[];
        foreach($native['jobs']??[] as $j){
            self::check(is_string($j['name']??null)&&self::positive($j['id']??null)&&!isset($ids[$j['id']])&&($j['conclusion']??null)==='success','Focused CI job missing, duplicate or not passing.');
            $actual[]=$j['name'];$ids[$j['id']]=true;
        }
        sort($actual,SORT_STRING);sort($expected,SORT_STRING);
        self::check($actual===$expected,'Focused job inventory differs.');
        foreach(['scope_artifact'=>'pos-private-rehearsal-scope','proof_artifact'=>'pos-private-rehearsal-fast-proof','pair_artifact'=>'pos-private-rehearsal-pair'] as $key=>$name){
            $a=$native[$key]??[];
            self::check(($a['name']??null)===$name&&($a['run_id']??null)===$run&&self::positive($a['id']??null)&&self::positive($a['bytes']??null)&&$a['bytes']<=1073741824&&self::hex($a['sha256']??null)&&is_int($a['expires_at']??null)&&$a['expires_at']>$now,'Native proof artifact invalid or expired.');
        }
        $p=$e['proof']??[];$rt=$p['runtime']??[];
        self::check(($p['base_commit']??null)===$acceptedBase['commit']&&($p['head_commit']??null)===$candidate['commit'],'Native proof scope differs.');
        if($schemaMode){
            self::check(($p['schema_from']??null)===$acceptedBase['schema']&&($p['schema_to']??null)===$candidate['schema']&&self::same($p['schema_migrations']??[],$s['schema_migrations'])&&!isset($p['no_migration']),'Native schema proof differs.');
        }else{
            self::check(($p['schema']??null)===$candidate['schema']&&!isset($p['migration_executed']),'Native no-migration proof differs.');
        }
        foreach(['prior'=>$acceptedBase,'candidate'=>$candidate] as $prefix=>$a)foreach(['archive_sha256','manifest_sha256'] as $key)self::check(($p[$prefix.'_'.$key]??null)===$a[$key],'Native package proof differs.');
        foreach(['apache','php','mariadb'] as $key)self::check(($rt[$key]??null)===self::RUNTIME[$key],'Native runtime differs.');
        self::check(is_string($rt['vc']??null)&&preg_match('/\A\d+\.\d+\.\d+\.\d+\z/D',$rt['vc'])===1&&version_compare($rt['vc'],self::RUNTIME['vc'],'>='),'Native VC runtime differs.');
        foreach(($schemaMode?self::SCHEMA_PROOFS:self::NATIVE_PROOFS) as $key)self::check(($p[$key]??null)===true,'Missing native application protection.');
    }
    public static function privateDecision(array $decision,int $baseSequence,int $schema,?int $targetSchema=null):void
    {
        $channel=$decision['domain']??null;$seat=match($channel){'beta'=>'stg-pilot-fbb0a9a3055a464a','stable'=>'cashier-7050-01',default=>null};
        $rollout=$decision['rollout']??[];$c=$decision['compatibility']??[];
        $targetSchema??=$schema;self::check($targetSchema>=$schema,'Invalid reviewed schema range.');
        $migration=$targetSchema===$schema?'none':'schema';
        self::check($seat!==null&&($decision['visibility']??null)==='private'&&($rollout['mode']??null)==='pilot'&&($rollout['customers']??null)===[$seat],'Scoped policy is one private seat only.');
        self::check(($c['platform']??null)==='windows'&&($c['architecture']??null)==='x64'&&($c['manager_min']??null)==='3.3.2'&&($c['manager_max']??null)==='3.3.2'&&($c['migration']??null)===$migration&&($c['schema_from_min']??null)===$schema&&($c['schema_from_max']??null)===$schema&&($c['schema_to']??null)===$targetSchema&&($c['from_sequence_min']??null)===$baseSequence&&($c['from_sequence_max']??null)===$baseSequence&&self::same($c['runtime_min']??[],self::RUNTIME)&&self::same($c['runtime_max']??[],self::RUNTIME),'Scoped policy requires exact reviewed installation compatibility.');
    }
}
