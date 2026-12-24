<?php

declare(strict_types=1);
require __DIR__.'/PosUpdateJournal.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try{$command=$argv[1]??'';$a=array_slice($argv,2);$result=match($command){'begin'=>count($a)===1?(static function(string $root):array{$payload=json_decode(stream_get_contents(STDIN,16384),true,16,JSON_THROW_ON_ERROR);return PosUpdateJournal::begin($root,$payload['original'],$payload['candidate'],$payload['mode']??'comprehensive',$payload['probe_database']??null);})($a[0]):throw new InvalidArgumentException('begin INSTALL_ROOT (generation JSON on stdin)'),'advance'=>count($a)===4?PosUpdateJournal::advance(...$a):throw new InvalidArgumentException('advance INSTALL_ROOT TRANSACTION STATE EVIDENCE_SHA256'),'inspect'=>count($a)===2?PosUpdateJournal::inspect(...$a):throw new InvalidArgumentException('inspect INSTALL_ROOT TRANSACTION'),default=>throw new InvalidArgumentException('Commands: begin, advance, inspect')};echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;}catch(Throwable $e){fwrite(STDERR,'POS update journal: '.$e->getMessage().PHP_EOL);exit(1);}
