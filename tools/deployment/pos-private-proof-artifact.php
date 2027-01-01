<?php
declare(strict_types=1);
/** Strict read-only extraction for verified GitHub proof artifacts. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
try{
    if($argc!==5)throw new RuntimeException('Use ZIP SHA256 BYTES ENTRY.');
    [$script,$path,$hash,$size,$entry]=$argv;
    if(!in_array($entry,['scope.json','private-fast-proof.json'],true)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash)||!ctype_digit($size)||!is_file($path)||is_link($path)||filesize($path)!==(int)$size||(int)$size<1||(int)$size>1024*1024||!hash_equals($hash,hash_file('sha256',$path)))throw new RuntimeException('Exact proof ZIP identity differs.');
    $zip=new ZipArchive();
    if($zip->open($path,ZipArchive::RDONLY)!==true)throw new RuntimeException('Invalid proof ZIP.');
    try{
        if($zip->numFiles!==1)throw new RuntimeException('Unexpected proof ZIP entries.');
        $st=$zip->statIndex(0);
        if(($st['name']??null)!==$entry||!is_int($st['size']??null)||$st['size']<1||$st['size']>65536)throw new RuntimeException('Unexpected proof file.');
        $os=0;$attr=0;
        if(!$zip->getExternalAttributesIndex(0,$os,$attr)||($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0&&(($attr>>16)&0170000)!==0100000))throw new RuntimeException('Nonregular proof ZIP entry.');
        $data=$zip->getFromIndex(0,65537);
        if(!is_string($data)||strlen($data)!==$st['size'])throw new RuntimeException('Proof ZIP length differs.');
        $decoded=json_decode($data,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($decoded)||array_is_list($decoded))throw new RuntimeException('Invalid proof JSON.');
        echo json_encode($decoded,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }finally{$zip->close();}
}catch(Throwable $e){fwrite(STDERR,'Private proof artifact refused: '.($e instanceof RuntimeException?$e->getMessage():'invalid proof artifact').PHP_EOL);exit(1);}
