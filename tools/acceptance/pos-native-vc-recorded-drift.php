<?php
declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosUpdateTrust.php';

// Disposable fixture only: simulate the descriptor of a machine on which
// Windows servicing already installed a newer compatible VC prerequisite.
// No OS changes, downgrade, or live POS installation use.
if(PHP_OS_FAMILY!=='Windows'||getenv('GITHUB_ACTIONS')!=='true'||$argc!==2||
    !preg_match('/\A\d+\z/D',(string)getenv('GITHUB_RUN_ID')))throw new RuntimeException('Disposable native VC fixture only.');
$root='C:\\POSLabMgr'.getenv('GITHUB_RUN_ID');
if(strcasecmp($argv[1],$root)!==0||!is_dir($root))throw new RuntimeException('Unexpected fixture installation.');
$file=$root.'/control/update-trust.json';
$d=PosUpdateTrust::decodeCanonical(PosUpdateTrust::read($file,65536),65536);
if($d['domain']!=='beta'||$d['runtime_sequence']!==4||$d['manager_sequence']!==2||
    $d['runtime_versions']['apache']!=='2.4.72'||$d['runtime_versions']['php']!=='8.4.29'||$d['runtime_versions']['mariadb']!=='11.8.9'||
    version_compare($d['runtime_versions']['vc'],'14.52.37025.0','<')||isset($d['runtime_component_proofs']['vc'])||
    file_exists($root.'/control/runtime-pending.json')||file_exists($root.'/config/apache/update-block.flag'))throw new RuntimeException('VC drift fixture requires completed independent runtime steps.');
$d['runtime_versions']['vc']='14.51.0.0';
$bytes=PosUpdateTrust::canonical($d);
$tmp=$file.'.fixture';
if(file_exists($tmp)||file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes)||!rename($tmp,$file))throw new RuntimeException('Cannot stage disposable recorded VC drift.');
echo "PASS simulated older VC descriptor only; actual Windows prerequisite not changed.\n";
