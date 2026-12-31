<?php
declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosManagerControl.php';
require_once dirname(__DIR__).'/deployment/PosRuntimePackage.php';
if(getenv('GITHUB_ACTIONS')!=='true'||PHP_OS_FAMILY!=='Windows'||$argc!==5)throw new RuntimeException('Disposable hosted manager publisher only.');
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
$rtMin=['apache'=>'2.4.71','php'=>'8.4.28','mariadb'=>'11.8.8','vc'=>'14.52.37025.0'];$rtMax=$rtMin;$rtMax['vc']='14.99.99999.0';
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
// Runtime package is built from the current reviewed vendor tree, but the
// independent installer fixture begins on actual PHP 8.4.28. No downgrade of
// any installed runtime occurs.
$vendor=$lab.'/runtime';
$pin=trim(file_get_contents($lab.'/runtime-sha.txt'));
$review=['php'=>['from'=>'8.4.28','to'=>'8.4.29','vendor_source'=>'https://downloads.php.net/~windows/releases/archives/php-8.4.29-Win32-vs17-x64.zip','vendor_sha256'=>'d330ec78316846eb34635bd4f84f0faac78245127e07fab78448478a7ee2b1d6','license'=>'https://www.php.net/license/']];
$runtime=PosRuntimePackage::build($vendor,$pin,$review,'2.0.2',$sha,2,$out,(int)$epoch);
delivery($runtime['directory'],PosRuntimePackage::inspect($runtime['directory'].'/release.zip',$runtime['directory'].'/manifest.json'),'runtime',4,'2.0.0','2.0.0','php-runtime-2');
// Once PHP sequence 2 is committed, advance the independent MariaDB engine
// from the separately reviewed 11.8.8 baseline, without application update.
$rtMin['php']='8.4.29';$rtMax['php']='8.4.29';
$review=['apache'=>['from'=>'2.4.71','to'=>'2.4.72','vendor_source'=>'https://www.apachelounge.com/download/VS18/binaries/httpd-2.4.72-261209-Win64-VS18.zip','vendor_sha256'=>'12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2','license'=>'https://www.apache.org/licenses/']];
$apache=PosRuntimePackage::build($vendor,$pin,$review,'2.0.3',$sha,3,$out,(int)$epoch);
delivery($apache['directory'],PosRuntimePackage::inspect($apache['directory'].'/release.zip',$apache['directory'].'/manifest.json'),'runtime',5,'2.0.0','2.0.0','apache-runtime-3');
$rtMin['apache']='2.4.72';$rtMax['apache']='2.4.72';

$review=['mariadb'=>['from'=>'11.8.8','to'=>'11.8.9','vendor_source'=>'https://archive.mariadb.org/mariadb-11.8.9/winx64-packages/mariadb-11.8.9-winx64.zip','vendor_sha256'=>'830c46727d9278eae212ae3eca44eeb9e71b2a68704e95f344a64fba7b1963f5','license'=>'https://mariadb.com/kb/en/mariadb-license/']];
$engine=PosRuntimePackage::build($vendor,$pin,$review,'2.0.4',$sha,4,$out,(int)$epoch);
delivery($engine['directory'],PosRuntimePackage::inspect($engine['directory'].'/release.zip',$engine['directory'].'/manifest.json'),'runtime',6,'2.0.0','2.0.0','maria-runtime-4');
// Simulate only the recorded older VC compatibility version, not an OS
// downgrade. The actual installed Microsoft runtime stays compatible.
$rtMin['mariadb']='11.8.9';$rtMax['mariadb']='11.8.9';$rtMin['vc']='14.51.0.0';
$vcCandidates=[];
foreach(glob($lab.'/runtime-package-fixtures/*',GLOB_ONLYDIR)?:[] as $d){
    $f=$d.'/manifest.json';if(!is_file($f))continue;
    $m=PosRuntimePackage::inspect($d.'/release.zip',$f);
    if(array_keys($m['components'])===['vc'])$vcCandidates[]=[$d,$m];
}
if(count($vcCandidates)!==1||$vcCandidates[0][1]['sequence']!==5||$vcCandidates[0][1]['components']['vc']['from']!=='14.51.0.0')throw new RuntimeException('Reviewed VC fixture missing or mismatched.');
delivery($vcCandidates[0][0],$vcCandidates[0][1],'runtime',7,'2.0.0','2.0.0','vc-runtime-5');


// Aggregate preserves app sequence 2 while delivering independent runtime
// sequence 2. Both publications share only the disposable lab trust root.
$appEnvelope=file_get_contents($out.'/app-2/package.json');
$phpEnvelope=file_get_contents($out.'/php-runtime-2/package.json');
$entry=static fn(string $raw):array=>array_intersect_key(PosUpdateTrust::payload($raw),array_flip(['release_id','package_type','sequence','visibility','archive_bytes','archive_sha256']))+['envelope_sha256'=>hash('sha256',$raw)];
// Independently sequenced manager and app bind the same catalog 3.
$managerEnvelope=file_get_contents($out.'/manager-2/package.json');
$managerCatalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>3,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[$entry($appEnvelope),$entry($managerEnvelope)]],$ck);
put($out.'/aggregate-app-manager.json',$managerCatalog);
foreach(['manager-2','app-2'] as $name)if(file_put_contents($out.'/'.$name.'/catalog.json',$managerCatalog)!==strlen($managerCatalog))throw new RuntimeException('Cannot bind exact manager aggregate catalog.');
$both=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>4,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[$entry($appEnvelope),$entry($phpEnvelope)]],$ck);
put($out.'/aggregate-app-php.json',$both);
// Native offline and online proofs must observe exactly the same catalog
// identity; no different bytes under an already seen version.
if(file_put_contents($out.'/php-runtime-2/catalog.json',$both)!==strlen($both))throw new RuntimeException('Cannot write exact aggregate runtime catalog.');
// After manager + independent runtime updates, exercise a genuine signed
// app-only schema migration over the same protected Beta trust in the lab.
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
$vcEnvelope=file_get_contents($out.'/vc-runtime-5/package.json');
$aggregate=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>8,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[$entry($schemaEnvelope),$entry($managerEnvelope),$entry($vcEnvelope)]],$ck);
put($out.'/aggregate-app-schema.json',$aggregate);
if(file_put_contents($out.'/app-schema-3/catalog.json',$aggregate)!==strlen($aggregate))throw new RuntimeException('Cannot bind signed schema aggregate catalog.');
echo json_encode(['root_sha256'=>hash('sha256',$root),'schema'=>$schema,'schema_target'=>$newSchema,'manager_1_bytes'=>$p['archive_bytes'],'manager_2_bytes'=>$p2['archive_bytes']],JSON_THROW_ON_ERROR),PHP_EOL;
