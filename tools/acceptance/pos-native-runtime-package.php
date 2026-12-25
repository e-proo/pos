<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosRuntimePackage.php';

if(getenv('GITHUB_ACTIONS')!=='true'||$argc!==5)throw new RuntimeException('Disposable native publisher fixture only.');
[$script,$source,$pin,$output,$commit]=$argv;
$vendor=json_decode(PosUpdateTrust::read($source.'/apache/vendor-notices/POS-runtime-sources.json',65536),true,16,JSON_THROW_ON_ERROR);
$vc=json_decode(PosUpdateTrust::read($source.'/prerequisites/vc-redist.json',65536),true,16,JSON_THROW_ON_ERROR);
$by=[];foreach($vendor as $c)$by[$c['name']]=$c;
// These base versions specify the laboratory package contract only. No claim
// that an older runtime has yet been installed or that an upgrade was run.
$reviews=[
    'apache'=>['from'=>'2.4.71','to'=>'2.4.72','vendor_source'=>$by['apache']['url'],'vendor_sha256'=>$by['apache']['sha'],'license'=>'https://www.apache.org/licenses/'],
    'php'=>['from'=>'8.4.28','to'=>'8.4.29','vendor_source'=>$by['php']['url'],'vendor_sha256'=>$by['php']['sha'],'license'=>'https://www.php.net/license/'],
    'mariadb'=>['from'=>'11.8.8','to'=>'11.8.9','vendor_source'=>$by['mariadb']['url'],'vendor_sha256'=>$by['mariadb']['sha'],'license'=>'https://mariadb.com/kb/en/mariadb-license/'],
    'vc'=>['from'=>'14.51.0.0','to'=>$vc['version'],'vendor_source'=>$vc['source'],'vendor_sha256'=>$vc['sha256'],'license'=>$vc['license']],
];
$seq=2;$proof=[];
foreach($reviews as $name=>$review){
    $built=PosRuntimePackage::build($source,$pin,[$name=>$review],'2.0.'.$seq,$commit,$seq,$output,1760000000);
    $m=PosRuntimePackage::inspect($built['directory'].'/release.zip',$built['directory'].'/manifest.json');
    if(array_keys($m['components'])!==[$name]||$m['components'][$name]['to']!==$review['to'])throw new RuntimeException('Unexpected runtime package component.');
    echo 'PASS actual reviewed vendor runtime tree: '.$name.' target '.$review['to'].' files '.count($m['files']).' archive bytes '.$built['archive_bytes'].PHP_EOL;
    $proof[$name]=['version'=>$review['to'],'files'=>count($m['files']),'archive_bytes'=>$built['archive_bytes'],'archive_sha256'=>$built['archive_sha256'],'manifest_sha256'=>$built['manifest_sha256'],'unsigned'=>true];$seq++;
}
file_put_contents($output.'/vendor-package-evidence.json',json_encode($proof,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL);
