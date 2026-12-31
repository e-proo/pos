<?php
declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosManagerControl.php';
require_once dirname(__DIR__).'/deployment/PosRuntimePackage.php';
if(getenv('GITHUB_ACTIONS')!=='true'||PHP_OS_FAMILY!=='Windows'||$argc!==5)throw new RuntimeException('Disposable hosted focused schema publisher only.');
[, $source,$lab,$sha,$epoch]=$argv;
if(!preg_match('/\A[a-f0-9]{40}\z/D',$sha)||!ctype_digit($epoch))throw new RuntimeException('Invalid checked-out source identity.');
$out=$lab.'/manager-fixtures';mkdir($out,0700);
$now=time();$schema=0;
foreach(glob($source.'/app/Database/Migrations/*.php')?:[] as $file){if(preg_match('/\A(\d{14})_/',basename($file),$m))$schema=max($schema,(int)$m[1]);}
if(!$schema)throw new RuntimeException('Missing migration ledger fixture target.');
function fkey():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('Fixture key generation failed');}
function pem(OpenSSLAsymmetricKey $k):string{return openssl_pkey_get_details($k)['key'];}
function kid(OpenSSLAsymmetricKey $k):string{return PosUpdateTrust::publicKeyId(pem($k));}
function put(string $p,string $s):void{if(file_exists($p)||file_put_contents($p,$s)!==strlen($s))throw new RuntimeException('Fixture output failed.');}
$rk=fkey();$ck=fkey();$pk=fkey();
$root=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,'keys'=>array_map(static fn($k)=>['id'=>kid($k),'pem'=>pem($k)],[$rk,$ck,$pk]),
'roles'=>['root'=>['keyids'=>[kid($rk)],'threshold'=>1],'catalog'=>['keyids'=>[kid($ck)],'threshold'=>1],'package'=>['keyids'=>[kid($pk)],'threshold'=>1]]],$rk);
put($out.'/root.json',$root);put($out.'/root-sha.txt',hash('sha256',$root));
$rtMin=['apache'=>'2.4.72','php'=>'8.4.29','mariadb'=>'11.8.9','vc'=>'14.52.37025.0'];$rtMax=$rtMin;$rtMax['vc']='14.99.99999.0';
function delivery(string $dir,array $m,string $type,int $cat,string $minManager,string $maxManager,string $name,?int $targetSchema=null):void{
    global $out,$now,$schema,$rtMin,$rtMax,$pk,$ck;
    $p=['format'=>1,'kind'=>'package','product'=>'pos','domain'=>'beta','root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,'release_id'=>$m['id'],'version'=>$m['version'],'sequence'=>$m['sequence'],'source_commit'=>$m['commit'],'package_type'=>$type,'visibility'=>'private','approval_sha256'=>str_repeat('a',64),'notes'=>'Disposable native manager fixture only',
    'archive_sha256'=>$m['archive_sha256'],'archive_bytes'=>$m['archive_bytes'],'file_manifest_sha256'=>hash_file('sha256',$dir.'/manifest.json'),
    'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>$minManager,'manager_max'=>$maxManager,'runtime_min'=>$rtMin,'runtime_max'=>$rtMax,'schema_from_min'=>$schema,'schema_from_max'=>$schema,'schema_to'=>$targetSchema??$schema,'migration'=>$targetSchema===null?'none':'schema','from_sequence_min'=>$m['sequence']-1,'from_sequence_max'=>$m['sequence']-1]];
    $signed=PosUpdateTrust::sign($p,$pk);
    $catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>$cat,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[['release_id'=>$p['release_id'],'package_type'=>$type,'sequence'=>$p['sequence'],'visibility'=>'private','envelope_sha256'=>hash('sha256',$signed),'archive_bytes'=>$p['archive_bytes'],'archive_sha256'=>$p['archive_sha256']]]],$ck);
    $d=$out.'/'.$name;mkdir($d);put($d.'/package.json',$signed);put($d.'/catalog.json',$catalog);copy($dir.'/release.zip',$d.'/release.zip');copy($dir.'/manifest.json',$d.'/manifest.json');
}
$deploy=$source.'/tools/deployment';
$p=PosManagerRelease::build($deploy,'1.0.0',$sha,1,$out,(int)$epoch);
delivery($p['directory'],PosManagerRelease::inspect($p['directory'].'/release.zip',$p['directory'].'/manifest.json'),'manager',1,'0.0.0','0.0.0','manager-1');
$path=$deploy.'/windows/Get-PosWindowsStatus.ps1';$original=file_get_contents($path);
try{file_put_contents($path,$original."\n# disposable manager version two fixture\n");$p2=PosManagerRelease::build($deploy,'2.0.0',$sha,2,$out,(int)$epoch);}
finally{file_put_contents($path,$original);}
delivery($p2['directory'],PosManagerRelease::inspect($p2['directory'].'/release.zip',$p2['directory'].'/manifest.json'),'manager',2,'1.0.0','1.0.0','manager-2');
$app=PosApplicationPackage::build($source,'3.4.5-beta-lab-manager-2',$sha,2,$out,(int)$epoch);
delivery($app['directory'],PosRelease::inspectUnsignedApplication($app['directory'].'/release.zip',$app['directory'].'/manifest.json'),'application',3,'2.0.0','2.0.0','app-2');
$entry=static fn(string $raw):array=>array_intersect_key(PosUpdateTrust::payload($raw),array_flip(['release_id','package_type','sequence','visibility','archive_bytes','archive_sha256']))+['envelope_sha256'=>hash('sha256',$raw)];
$managerEnvelope=file_get_contents($out.'/manager-2/package.json');
$appEnvelope=file_get_contents($out.'/app-2/package.json');
$managerCatalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>3,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[$entry($appEnvelope),$entry($managerEnvelope)]],$ck);
foreach(['manager-2','app-2'] as $name)if(file_put_contents($out.'/'.$name.'/catalog.json',$managerCatalog)!==strlen($managerCatalog))throw new RuntimeException('Cannot bind exact manager aggregate catalog.');
// Focused acceptance starts from checked, currently reviewed runtime. No
// claim of an independent runtime upgrade or full release acceptance.
$rtMin['vc']='14.52.37025.0';
// Derive the disposable migration after the checked-out source ledger.
$schemaTime=DateTimeImmutable::createFromFormat('!YmdHis',(string)$schema,new DateTimeZone('UTC'));
if($schemaTime===false||$schemaTime->format('YmdHis')!==(string)$schema)throw new RuntimeException('Fixture schema is not a valid migration timestamp.');
$newSchema=(int)$schemaTime->modify('+1 second')->format('YmdHis');
if($schema>=$newSchema)throw new RuntimeException('Fixture migration timestamp must be newer than existing ledger.');
$migration=$source.'/app/Database/Migrations/'.$newSchema.'_Pos56LabOnly.php';
try{
    put($migration,<<<'MIG'
<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
class Pos56LabOnly extends Migration
{
    public function up()
    {
        $this->forge->addField(['id'=>['type'=>'INT','constraint'=>11,'auto_increment'=>true],'value'=>['type'=>'VARCHAR','constraint'=>80]]);
        $this->forge->addKey('id',true);
        $this->forge->createTable('pos56_lab_only');
    }
    public function down(){ $this->forge->dropTable('pos56_lab_only',true); }
}
MIG);
    $app3=PosApplicationPackage::build($source,'3.4.5-beta-lab-manager-schema-3',$sha,3,$out,(int)$epoch);
    delivery($app3['directory'],PosRelease::inspectUnsignedApplication($app3['directory'].'/release.zip',$app3['directory'].'/manifest.json'),'application',8,'2.0.0','2.0.0','app-schema-3',$newSchema);
}finally{if(is_file($migration))unlink($migration);}
$schemaEnvelope=file_get_contents($out.'/app-schema-3/package.json');
$aggregate=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>8,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[$entry($schemaEnvelope),$entry($managerEnvelope)]],$ck);
put($out.'/aggregate-app-schema.json',$aggregate);
if(file_put_contents($out.'/app-schema-3/catalog.json',$aggregate)!==strlen($aggregate))throw new RuntimeException('Cannot bind signed schema aggregate catalog.');
echo json_encode(['root_sha256'=>hash('sha256',$root),'schema'=>$schema,'schema_target'=>$newSchema,'manager_1_bytes'=>$p['archive_bytes'],'manager_2_bytes'=>$p2['archive_bytes']],JSON_THROW_ON_ERROR),PHP_EOL;
