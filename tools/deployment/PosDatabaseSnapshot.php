<?php

declare(strict_types=1);

/** Database-only snapshot primitive for the maintenance adapter. Does not restore/drop any DB. */
final class PosDatabaseSnapshot
{
    private static function fail(string $message): never { throw new RuntimeException($message); }
    private static function digest(string $path): string { return hash_file('sha256', $path) ?: self::fail('Cannot calculate snapshot hash.'); }

    public static function capture(string $dumpExecutable, string $clientOptions, string $database, string $backupRoot,int $liveReserve=0): array
    {
        if (!preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $database)) self::fail('Invalid database identifier.');
        if (!is_file($dumpExecutable) || !is_file($clientOptions) || is_link($clientOptions)) self::fail('Missing dump client or protected client options file.');
        $dumpExecutable = realpath($dumpExecutable) ?: self::fail('Invalid dump client.');
        $clientOptions = realpath($clientOptions) ?: self::fail('Invalid client options file.');
        $root = realpath($backupRoot) ?: self::fail('Backup directory must already exist and be private.');
        // Explicit executable/argv array; the password is only in a protected local option file.
        // No --databases or --add-drop-database: the original database name is not restored automatically.
        $snapshotId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8));
        $temporary = $root . DIRECTORY_SEPARATOR . '.snapshot-' . $snapshotId;
        $target = $root . DIRECTORY_SEPARATOR . $snapshotId;
        if (!mkdir($temporary, 0700)) self::fail('Cannot create private snapshot staging.');
        $dump = $temporary . DIRECTORY_SEPARATOR . 'database.sql';
        $stderr = $temporary . DIRECTORY_SEPARATOR . 'dump.stderr';
        $process = null; $pipes = []; $exit = null;$stream=null;
        try {
            $command = [$dumpExecutable, '--defaults-file=' . $clientOptions, '--single-transaction', '--quick', '--skip-lock-tables', '--routines', '--triggers', '--events', '--hex-blob', '--default-character-set=utf8mb4', '--', $database];
            // Online capture streams stdout into a bounded private file so a
            // growing dump cannot consume the disk space reserved for live sales.
            if($liveReserve<0)self::fail('Invalid live database reserve.');
            $stdout=$liveReserve>0?['pipe','w']:['file',$dump,'wb'];
            $process = proc_open($command, [0=>['pipe','r'],1=>$stdout,2=>['file',$stderr,'wb']], $pipes, null, null, ['bypass_shell'=>true]);
            if (!is_resource($process)) self::fail('Cannot start MariaDB dump.');
            fclose($pipes[0]);
            if($liveReserve>0){
                $stream=fopen($dump,'xb');if(!$stream)self::fail('Cannot open private online dump.');
                $total=0;
                while(!feof($pipes[1])){
                    $chunk=fread($pipes[1],1048576);if($chunk===false||($chunk===''&&!feof($pipes[1])))self::fail('Cannot read online dump.');
                    $length=strlen($chunk);$total+=$length;$free=disk_free_space($temporary);
                    clearstatcache(true,$stderr);
                    if($total>8*1024*1024*1024||$free===false||$free<$liveReserve+$length||filesize($stderr)>65536)self::fail('Online dump capacity limit reached.');
                    for($i=0;$i<$length;){$n=fwrite($stream,substr($chunk,$i));if(!$n)self::fail('Cannot write online dump.');$i+=$n;}
                }
                fclose($pipes[1]);fclose($stream);$stream=null;
            }
            $exit = proc_close($process); $process = null;
            if ($exit !== 0 || !is_file($dump) || filesize($dump) === 0) self::fail('Database snapshot failed; active data was not changed.');
            // Warnings remain local to private logs, never copied to a customer-facing error.
            if (is_file($stderr)) unlink($stderr);
            $stream = fopen($dump, 'r+b');
            if (!$stream) self::fail('Cannot open database snapshot.');
            try { if (function_exists('fsync') && !fsync($stream)) self::fail('Cannot flush database snapshot.'); } finally { fclose($stream); }
            $manifest = ['format'=>1,'snapshot_id'=>$snapshotId,'database'=>$database,'created_utc'=>gmdate('c'),'database_sql_bytes'=>filesize($dump),'database_sql_sha256'=>self::digest($dump)];
            $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            if (file_put_contents($temporary . '/manifest.json', $json) !== strlen($json)) self::fail('Cannot write snapshot manifest.');
            self::verify($temporary);
            if (file_exists($target) || !rename($temporary, $target)) self::fail('Cannot publish completed snapshot.');
            return ['snapshot'=>$target,'database'=>$database,'bytes'=>$manifest['database_sql_bytes'],'sha256'=>$manifest['database_sql_sha256'],'scope'=>'database_only','restore_verified'=>false];
        } catch (Throwable $error) {
            // Failed snapshots never appear as valid restore points. Keep bounded, private
            // diagnostics for an administrator without sending them to the cashier/UI.
            $failure = ['state'=>'failed','snapshot_id'=>$snapshotId,'created_utc'=>gmdate('c'),'client_exit'=>$exit,'reason'=>'snapshot_failed'];
            $diagnostic = $root . DIRECTORY_SEPARATOR . 'failed-' . $snapshotId . '.json';
            @file_put_contents($diagnostic, json_encode($failure, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
            if (is_file($stderr)) {
                $details = @file_get_contents($stderr, false, null, 0, 65536);
                if (is_string($details) && $details !== '') @file_put_contents($root . DIRECTORY_SEPARATOR . 'failed-' . $snapshotId . '.log', $details, LOCK_EX);
            }
            throw $error;
        } finally {
            if(is_resource($stream))fclose($stream);
            if(isset($pipes[1])&&is_resource($pipes[1]))fclose($pipes[1]);
            if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            if (is_dir($temporary)) {
                // Only known files in this uniquely created temporary folder, never customer data.
                foreach (['database.sql','manifest.json','dump.stderr'] as $file) if (is_file($temporary . '/' . $file)) unlink($temporary . '/' . $file);
                rmdir($temporary);
            }
        }
    }

    public static function verify(string $directory): array
    {
        $root = realpath($directory) ?: self::fail('Snapshot directory not found.');
        $file = $root . DIRECTORY_SEPARATOR . 'manifest.json'; $dump = $root . DIRECTORY_SEPARATOR . 'database.sql';
        if (is_link($file) || is_link($dump) || !is_file($file) || !is_file($dump) || filesize($file) > 65536) self::fail('Incomplete or unsafe snapshot.');
        $manifest = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== 1 || !is_string($manifest['database'] ?? null) || !preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $manifest['database'])
            || !is_int($manifest['database_sql_bytes'] ?? null) || $manifest['database_sql_bytes'] < 1 || filesize($dump) !== $manifest['database_sql_bytes']
            || !is_string($manifest['database_sql_sha256'] ?? null) || !hash_equals($manifest['database_sql_sha256'], self::digest($dump))) self::fail('Snapshot is corrupt or incomplete.');
        return ['database'=>$manifest['database'],'bytes'=>$manifest['database_sql_bytes'],'sha256'=>$manifest['database_sql_sha256'],'integrity_verified'=>true,'restore_verified'=>false];
    }
}
