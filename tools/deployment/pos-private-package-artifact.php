<?php
declare(strict_types=1);
require __DIR__.'/PosRelease.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
try{
    if($argc!==4)throw new RuntimeException('Use ARTIFACT SHA256 BYTES.');
    [$script,$path,$sha,$size]=$argv;
    if(!is_file($path)||is_link($path)||!preg_match('/\A[a-f0-9]{64}\z/D',$sha)||!ctype_digit($size)||filesize($path)!==(int)$size||(int)$size<1||(int)$size>1073741824||!hash_equals($sha,hash_file('sha256',$path)))throw new RuntimeException('Outer unsigned package identity differs.');
    $zip=new ZipArchive();if($zip->open($path,ZipArchive::RDONLY)!==true)throw new RuntimeException('Cannot inspect artifact ZIP.');
    $required=['build-evidence.json','manifest.json','release.zip','sbom.cdx.json'];$hashes=[];$json=[];$total=0;
    try{
        if($zip->numFiles!==4)throw new RuntimeException('Unexpected artifact inventory.');
        for($i=0;$i<$zip->numFiles;$i++){
            $st=$zip->statIndex($i);$n=$st['name']??null;
            if(!in_array($n,$required,true)||isset($hashes[$n])||!is_int($st['size']??null)||$st['size']<1||($total+=$st['size'])>1073741824)throw new RuntimeException('Unsafe artifact entry.');
            $os=0;$attr=0;if(!$zip->getExternalAttributesIndex($i,$os,$attr)||($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0&&(($attr>>16)&0170000)!==0100000))throw new RuntimeException('Nonregular artifact entry.');
            $stream=$zip->getStream($n);if($stream===false)throw new RuntimeException('Missing artifact entry.');
            $h=hash_init('sha256');$bytes=0;$buffer='';
            try{while(!feof($stream)){$c=fread($stream,65536);if($c===false||($bytes+=strlen($c))>$st['size'])throw new RuntimeException('Artifact length differs.');hash_update($h,$c);if($n!=='release.zip'){$buffer.=$c;if(strlen($buffer)>16777216)throw new RuntimeException('Oversized metadata.');}}}finally{fclose($stream);}
            if($bytes!==$st['size'])throw new RuntimeException('Artifact truncated.');
            $hashes[$n]=hash_final($h);
            if($n!=='release.zip')$json[$n]=json_decode($buffer,true,64,JSON_THROW_ON_ERROR);
        }
    }finally{$zip->close();}
    $m=$json['manifest.json'];$e=$json['build-evidence.json'];
    if(!is_array($m)||!is_array($e)||($m['commit']??null)!==($e['source_commit']??null)||($m['sequence']??null)!==($e['sequence']??null)||($m['archive_sha256']??null)!==$hashes['release.zip']||($e['archive_sha256']??null)!==$hashes['release.zip']||($e['file_manifest_sha256']??null)!==$hashes['manifest.json']||($e['sbom_sha256']??null)!==$hashes['sbom.cdx.json'])throw new RuntimeException('Unsigned artifact metadata differs.');
    echo json_encode(['commit'=>$m['commit'],'sequence'=>$m['sequence'],'version'=>$m['version'],'archive_sha256'=>$hashes['release.zip'],'manifest_sha256'=>$hashes['manifest.json'],'artifact_sha256'=>$sha],JSON_THROW_ON_ERROR);
}catch(Throwable $e){fwrite(STDERR,'Scoped candidate artifact refused: '.($e instanceof RuntimeException?$e->getMessage():'invalid archive').PHP_EOL);exit(1);}
