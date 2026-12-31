<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosApplicationPlan.php';

if(PHP_OS_FAMILY!=='Windows'||getenv('GITHUB_ACTIONS')!=='true'||$argc!==7)throw new RuntimeException('Disposable Windows publisher fixture only.');
[, $source,$install,$lab,$commit,$epoch,$schema]=$argv;
if(!preg_match('/\AC:\\\\POSLab[0-9]+\z/iD',$install)||!ctype_digit($schema)||!ctype_digit($epoch))throw new RuntimeException('Invalid disposable install.');
$schema=(int)$schema;$epoch=(int)$epoch;
function fKey():OpenSSLAsymmetricKey{return openssl_pkey_new(['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA])?:throw new RuntimeException('Fixture key generation failed');}
function fPem(OpenSSLAsymmetricKey $k):string{return openssl_pkey_get_details($k)['key'];}
function fId(OpenSSLAsymmetricKey $k):string{return PosUpdateTrust::publicKeyId(fPem($k));}
function h(string $p):string{return hash_file('sha256',$p);}
function put(string $path,string $raw):void{if(file_exists($path)||file_put_contents($path,$raw)!==strlen($raw))throw new RuntimeException('Fixture output failed.');}
$control=$install.'/control';$out=$lab.'/v2-apply';mkdir($out,0700);
// The hosted Windows image may contain a newer shared x64 VC package.
// The three private runtimes must be the exact reviewed bundle versions.
// Bind the actually measured compatible VC version instead of pretending
// the installer downgraded Windows to its minimum pinned requirement.
$rt=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
if(!is_array($rt)||count($rt)!==4||($rt['apache']??null)!=='2.4.72'||($rt['php']??null)!=='8.4.29'||($rt['mariadb']??null)!=='11.8.9'||
    !is_string($rt['vc']??null)||!preg_match('/\A14\.[0-9]{1,2}\.[0-9]{1,6}\.[0-9]{1,6}\z/D',$rt['vc'])||version_compare($rt['vc'],'14.52.37025.0','<'))throw new RuntimeException('Measured disposable runtime differs from reviewed bundle or compatible VC minimum.');
$now=time();$rk=fKey();$ck=fKey();$pk=fKey();$keys=[$rk,$ck,$pk];
$root=PosUpdateTrust::sign(['format'=>1,'kind'=>'root','product'=>'pos','domain'=>'beta','version'=>1,'issued_at'=>$now-60,'expires_at'=>$now+86400,
    'keys'=>array_map(static fn($k)=>['id'=>fId($k),'pem'=>fPem($k)],$keys),
    'roles'=>['root'=>['keyids'=>[fId($rk)],'threshold'=>1],'catalog'=>['keyids'=>[fId($ck)],'threshold'=>1],'package'=>['keyids'=>[fId($pk)],'threshold'=>1]]],$rk);
$anchor=hash('sha256',$root);
PosUpdateTrustStore::initialize($control.'/update-trust',$root,$anchor,'beta',$now);
mkdir($control.'/update-candidates',0700);
put($control.'/update-trust.json',PosUpdateTrust::canonical(['format'=>1,'domain'=>'beta','anchor_sha256'=>$anchor,'initial_schema_version'=>$schema,'manager_version'=>'1.0.0',
    'runtime_versions'=>$rt,'manager_sequence'=>1,'runtime_sequence'=>1,'installer_sequence'=>1]));
function makePackage(int $seq,string $migration,int $from,int $to):void{
    global $source,$out,$commit,$epoch,$now,$rt,$pk,$ck;
    $p=PosApplicationPackage::build($source,'3.4.5-beta-lab-'.$seq,$commit,$seq,$out,$epoch);
    $dir=$p['directory'];$m=PosRelease::inspectUnsignedApplication($dir.'/release.zip',$dir.'/manifest.json');
    $approval=['format'=>1,'source_commit'=>$commit,'archive_sha256'=>$m['archive_sha256'],'file_manifest_sha256'=>h($dir.'/manifest.json'),'build_evidence_sha256'=>h($dir.'/build-evidence.json'),
        'sbom_sha256'=>h($dir.'/sbom.cdx.json'),'domain'=>'beta','root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+86400,'visibility'=>'private','notes'=>'Disposable apply fixture only; synthetic changes not a source release.',
        'compatibility'=>['platform'=>'windows','architecture'=>'x64','manager_min'=>'1.0.0','manager_max'=>'1.0.0','runtime_min'=>$rt,'runtime_max'=>$rt,
        'schema_from_min'=>$from,'schema_from_max'=>$from,'schema_to'=>$to,'migration'=>$migration,'from_sequence_min'=>$seq-1,'from_sequence_max'=>$seq-1]];
    $approvalPath=$dir.'/fixture-approval.json';put($approvalPath,PosUpdateTrust::canonical($approval));$pm=PosApplicationPackage::compose($dir,$approvalPath);
    $signed=PosUpdateTrust::sign($pm,$pk);
    $catalog=PosUpdateTrust::sign(['format'=>1,'kind'=>'catalog','product'=>'pos','domain'=>'beta','version'=>$seq-2,'root_version'=>1,'issued_at'=>$now-30,'expires_at'=>$now+3600,'packages'=>[PosApplicationPackage::catalogEntry($signed)]],$ck);
    $delivery=$out.'/delivery-'.$seq;mkdir($delivery,0700);
    put($delivery.'/package.json',$signed);put($delivery.'/catalog.json',$catalog);copy($dir.'/release.zip',$delivery.'/release.zip');copy($dir.'/manifest.json',$delivery.'/manifest.json');
}
$view=$source.'/app/Views/login.php';$original=file_get_contents($view);
$index=$source.'/public/index.php';$originalIndex=file_get_contents($index);
// Keep the disposable migration strictly above the measured application ledger.
$schemaTime=DateTimeImmutable::createFromFormat('!YmdHis',(string)$schema,new DateTimeZone('UTC'));
if($schemaTime===false||$schemaTime->format('YmdHis')!==(string)$schema)throw new RuntimeException('Fixture schema is not a valid migration timestamp.');
$newSchema=(int)$schemaTime->modify('+1 second')->format('YmdHis');
if($schema>=$newSchema)throw new RuntimeException('Fixture migration timestamp must be newer than existing ledger.');
$migration=$source.'/app/Database/Migrations/'.$newSchema.'_Pos49LabOnly.php';
try{
    file_put_contents($view,$original."\n<!-- disposable POS49 fast fixture -->\n");
    makePackage(3,'none',$schema,$schema);
    put($migration,<<<'MIG'
<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
class Pos49LabOnly extends Migration
{
    public function up()
    {
        $this->forge->addField(['id'=>['type'=>'INT','constraint'=>11,'auto_increment'=>true],'value'=>['type'=>'VARCHAR','constraint'=>80]]);
        $this->forge->addKey('id',true);
        $this->forge->createTable('pos49_lab_only');
    }
    public function down(){ $this->forge->dropTable('pos49_lab_only',true); }
}
MIG);
    makePackage(4,'schema',$schema,$newSchema);
    file_put_contents($index,'<?php http_response_code(503); echo "disposable POS49 induced failure"; exit;');
    makePackage(5,'none',$newSchema,$newSchema);
}finally{
    file_put_contents($view,$original);file_put_contents($index,$originalIndex);
    if(is_file($migration))unlink($migration);
}
echo json_encode(['fixture'=>true,'new_schema'=>$newSchema,'deliveries'=>[3,4,5]],JSON_THROW_ON_ERROR),PHP_EOL;
