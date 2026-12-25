<?php

declare(strict_types=1);
require __DIR__.'/PosFullBackup.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try{$args=array_slice($argv,2);$r=match($argv[1]??''){'key'=>count($args)===1?PosFullBackup::generateKey(...$args):throw new InvalidArgumentException('key PROTECTED_NEW_KEY_FILE'),'capture'=>count($args)===4?PosFullBackup::capture(...$args):throw new InvalidArgumentException('capture INSTALLATION DB_SNAPSHOT PRIVATE_BACKUP_ROOT RECOVERY_KEY'),'verify-retention'=>count($args)===3?PosFullBackup::verifyForRetention(...$args):throw new InvalidArgumentException('verify-retention ENCRYPTED_BACKUP RECOVERY_KEY PROTECTED_WORK_DIRECTORY'),'restore-stage'=>count($args)===3?PosFullBackup::restoreStage(...$args):throw new InvalidArgumentException('restore-stage ENCRYPTED_BACKUP RECOVERY_KEY NEW_PRIVATE_DIRECTORY'),default=>throw new InvalidArgumentException('Commands: key, capture, restore-stage, verify-retention')};echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;}catch(Throwable $e){fwrite(STDERR,'POS full backup: '.$e->getMessage().PHP_EOL);exit(1);}
