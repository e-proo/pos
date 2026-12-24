<?php

declare(strict_types=1);

/** Durable maintenance journal. The native service adapter must perform and prove each step.
 * This component never starts a service, runs SQL, or opens sales traffic.
 */
final class PosUpdateJournal
{
    private const NEXT = [
        'prepared' => 'maintenance_closed',
        'maintenance_closed' => 'backup_verified',
        'backup_verified' => 'candidate_restored',
        'candidate_restored' => 'candidate_migrated',
        'candidate_migrated' => 'candidate_healthy',
        'candidate_healthy' => 'switching',
        'switching' => 'switched_locked',
        'switched_locked' => 'committed',
        'rollback_pending' => 'rolled_back_locked',
        'rolled_back_locked' => 'aborted',
    ];
    private const TERMINAL = ['committed', 'aborted'];

    private static function fail(string $message): never { throw new RuntimeException($message); }
    private static function json(array $data): string { return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"; }

    private static function generation(array $generation, bool $candidate): array
    {
        if (!is_string($generation['id'] ?? null) || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}\z/D', $generation['id'])
            || strlen($generation['id']) > 105 || !is_int($generation['sequence'] ?? null) || $generation['sequence'] < 1
            || !is_string($generation['database'] ?? null) || !preg_match('/\Apos_[a-z0-9_]{1,55}\z/D', $generation['database'])
            || ($candidate && !str_starts_with($generation['database'], 'pos_candidate_'))) self::fail('Invalid release generation or isolated database.');
        return ['id' => $generation['id'], 'sequence' => $generation['sequence'], 'database' => $generation['database']];
    }

    private static function root(string $installation): string
    {
        $installation = realpath($installation) ?: self::fail('Installation must already exist.');
        $control = $installation . DIRECTORY_SEPARATOR . 'control';
        if (is_link($control) || (!is_dir($control) && !mkdir($control, 0700))) self::fail('Unsafe control directory.');
        return $control;
    }

    private static function locked(string $control, callable $operation): array
    {
        $path = $control . DIRECTORY_SEPARATOR . '.update.lock';
        if (is_link($path)) self::fail('Unsafe maintenance lock.');
        $lock = fopen($path, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) self::fail('An update operation is already running.');
        try { return $operation(); } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private static function directory(string $control, string $transaction): string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $transaction)) self::fail('Invalid transaction ID.');
        $dir = $control . DIRECTORY_SEPARATOR . $transaction;
        if (!is_dir($dir) || is_link($dir)) self::fail('Update transaction does not exist.');
        return $dir;
    }

    private static function append(string $directory, array $event): void
    {
        $name = sprintf('%06d.json', $event['event']);
        $target = $directory . DIRECTORY_SEPARATOR . $name;
        $tmp = $directory . DIRECTORY_SEPARATOR . '.writing-' . bin2hex(random_bytes(12));
        $raw = self::json($event);
        $stream = fopen($tmp, 'xb');
        if (!$stream) self::fail('Cannot write update journal.');
        try {
            if (fwrite($stream, $raw) !== strlen($raw) || !fflush($stream) || (function_exists('fsync') && !fsync($stream))) self::fail('Cannot persist update journal.');
        } finally { fclose($stream); }
        try {
            if (file_exists($target) || is_link($target) || !rename($tmp, $target)) self::fail('Cannot publish journal event.');
        } finally { if (is_file($tmp)) unlink($tmp); }
    }

    private static function allowed(string $from, string $to): bool
    {
        if (in_array($from, self::TERMINAL, true)) return false;
        return (self::NEXT[$from] ?? null) === $to
            || ($to === 'rollback_pending' && !in_array($from, ['rollback_pending', 'rolled_back_locked'], true));
    }

    /** Hash-linked immutable events make interrupted writes and corruption visible. */
    private static function read(string $directory): array
    {
        $files = glob($directory . DIRECTORY_SEPARATOR . '??????.json') ?: [];
        sort($files, SORT_STRING);
        if (!$files) self::fail('Missing journal events; do not start the app.');
        $previous = null; $lastHash = null; $index = 0;
        foreach ($files as $file) {
            if (is_link($file) || filesize($file) > 65536 || basename($file) !== sprintf('%06d.json', ++$index)) self::fail('Journal sequence is corrupt; remain in maintenance.');
            $raw = file_get_contents($file);
            if ($raw === false) self::fail('Cannot read update journal.');
            $event = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($event) || ($event['event'] ?? null) !== $index || !array_key_exists('previous_sha256', $event) || $event['previous_sha256'] !== $lastHash
                || !is_string($event['state'] ?? null)) self::fail('Journal chain mismatch; remain in maintenance.');
            $mode = $event['mode'] ?? 'comprehensive';
            if (!in_array($mode, ['comprehensive','fast'], true)) self::fail('Invalid update journal mode.');
            $candidate = self::generation($event['candidate'] ?? [], $mode === 'comprehensive');
            $original = self::generation($event['original'] ?? [], false);
            $probe = $event['probe_database'] ?? $candidate['database'];
            self::validateOperation($original,$candidate,$mode,$probe);
            if ($previous === null) {
                if ($event['state'] !== 'prepared') self::fail('Invalid initial journal state.');
            } elseif (!self::allowed($previous['state'], $event['state']) || $previous['candidate'] !== $candidate || $previous['original'] !== $original || ($previous['mode'] ?? 'comprehensive') !== $mode || ($previous['probe_database'] ?? $previous['candidate']['database']) !== $probe
                || !is_string($event['evidence_sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $event['evidence_sha256'])) {
                self::fail('Invalid journal transition; remain in maintenance.');
            }
            $lastHash = hash('sha256', $raw);
            $previous = $event;
        }
        return ['event' => $previous, 'sha256' => $lastHash];
    }

    /** The native adapter must close service traffic before recording maintenance_closed. */
    private static function validateOperation(array $original,array $candidate,string $mode,string $probe): void
    {
        if (!in_array($mode,['fast','comprehensive'],true)||$candidate['sequence']<=$original['sequence']||$candidate['id']===$original['id']
            ||!preg_match('/\Apos_candidate_[a-z0-9_]{1,41}\z/D',$probe)||$probe===$original['database']
            ||($mode==='fast'&&$candidate['database']!==$original['database'])
            ||($mode==='comprehensive'&&($candidate['database']===$original['database']||$probe!==$candidate['database']))) self::fail('Upgrade requires a newer generation and separately isolated probe database.');
    }

    public static function begin(string $installation, array $original, array $candidate,string $mode='comprehensive',?string $probe=null): array
    {
        $original = self::generation($original, false);
        $candidate = self::generation($candidate, $mode==='comprehensive');
        $probe ??= $candidate['database'];
        self::validateOperation($original,$candidate,$mode,$probe);
        $control = self::root($installation);
        return self::locked($control, static function () use ($control, $original, $candidate,$mode,$probe): array {
            $latest = null;
            foreach (scandir($control) ?: [] as $entry) {
                if (!preg_match('/\A[a-f0-9]{32}\z/D', $entry)) continue;
                $saved = self::read(self::directory($control, $entry))['event'];
                if (!in_array($saved['state'], self::TERMINAL, true)) self::fail('Unfinished update exists; inspect and recover it before starting another.');
                if ($saved['state'] === 'committed' && ($latest === null || $saved['candidate']['sequence'] > $latest['sequence'])) $latest = $saved['candidate'];
            }
            if ($latest !== null && $latest !== $original) self::fail('Original generation does not match the last committed generation.');
            $id = bin2hex(random_bytes(16));
            $directory = $control . DIRECTORY_SEPARATOR . $id;
            if (!mkdir($directory, 0700)) self::fail('Cannot create maintenance transaction.');
            $event = ['event' => 1, 'state' => 'prepared', 'previous_sha256' => null, 'original' => $original, 'candidate' => $candidate, 'time_utc' => gmdate('c')];
            if($mode==='fast'){$event['mode']=$mode;$event['probe_database']=$probe;}
            self::append($directory, $event);
            return ['transaction' => $id, 'state' => $event['state']];
        });
    }

    /** evidence_sha256 references durable local adapter evidence; no passwords or raw data in journal. */
    public static function advance(string $installation, string $transaction, string $state, string $evidenceSha256): array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $evidenceSha256)) self::fail('A SHA-256 evidence reference is required.');
        $control = self::root($installation);
        return self::locked($control, static function () use ($control, $transaction, $state, $evidenceSha256): array {
            $directory = self::directory($control, $transaction);
            $read = self::read($directory); $last = $read['event'];
            if (!self::allowed($last['state'], $state)) self::fail('Illegal maintenance transition; do not open sales traffic.');
            $event = ['event' => $last['event'] + 1, 'state' => $state, 'previous_sha256' => $read['sha256'], 'original' => $last['original'], 'candidate' => $last['candidate'], 'evidence_sha256' => $evidenceSha256, 'time_utc' => gmdate('c')];
            if(isset($last['mode'])){$event['mode']=$last['mode'];$event['probe_database']=$last['probe_database'];}
            self::append($directory, $event);
            return ['transaction' => $transaction, 'state' => $state];
        });
    }

    public static function inspect(string $installation, string $transaction): array
    {
        $control = self::root($installation);
        return self::locked($control, static function () use ($control, $transaction): array {
            $last = self::read(self::directory($control, $transaction))['event'];
            $state = $last['state'];
            $action = match ($state) {
                'committed' => 'resume_only_committed_candidate_no_automatic_old_database_restore',
                'aborted' => 'resume_verified_original',
                'switching', 'switched_locked' => 'keep_closed_reconcile_service_generation_before_commit_or_rollback',
                'rollback_pending', 'rolled_back_locked' => 'keep_closed_verify_original_before_abort',
                default => 'keep_closed_resume_verified_step_or_prepare_rollback',
            };
            return ['transaction' => $transaction, 'state' => $state, 'original' => $last['original'], 'candidate' => $last['candidate'], 'mode'=>$last['mode']??'comprehensive','probe_database'=>$last['probe_database']??$last['candidate']['database'], 'recovery_action' => $action, 'may_reopen' => in_array($state, self::TERMINAL, true)];
        });
    }
}
