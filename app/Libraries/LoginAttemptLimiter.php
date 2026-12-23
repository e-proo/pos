<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Persist short-lived login counters outside the application cache. The single
 * local-file mutex makes admission atomic across PHP workers on the POS server.
 * No credentials, raw usernames or IP addresses are written to this file.
 */
final class LoginAttemptLimiter
{
    private const MAX_ENTRIES = 4096;
    private const MAX_BYTES = 1048576;
    private bool $newlyBlocked = false;

    public function __construct(private readonly string $directory)
    {
    }

    /** @param array<string, int> $limits HMAC keys and maximum attempts. */
    public function reserve(array $limits, int $seconds, ?int $now = null): int
    {
        $now ??= time();
        $this->newlyBlocked = false;
        return $this->withState(function (array &$state) use ($limits, $seconds, $now): int {
            $retryAfter = 0;
            foreach ($limits as $key => $limit) {
                if (isset($state[$key])) {
                    // Bound a prior window if the clock moved backwards or
                    // the owner shortened the configuration.
                    $state[$key]['until'] = min($state[$key]['until'], $now + $seconds);
                }
                if (isset($state[$key]) && $state[$key]['count'] >= $limit) {
                    $retryAfter = max($retryAfter, $state[$key]['until'] - $now);
                    if (empty($state[$key]['reported'])) {
                        $state[$key]['reported'] = true;
                        $this->newlyBlocked = true;
                    }
                }
            }
            if ($retryAfter > 0) {
                // Rejected attempts neither extend the lock nor consume another
                // account's shared-network budget.
                return $retryAfter;
            }
            $new = count(array_diff_key($limits, $state));
            if (count($state) + $new > self::MAX_ENTRIES) {
                return max(1, min(array_column($state, 'until')) - $now);
            }
            foreach ($limits as $key => $limit) {
                $state[$key] ??= ['count' => 0, 'until' => $now + $seconds];
                $state[$key]['count']++;
            }
            return 0;
        }, $now);
    }

    public function newlyBlocked(): bool
    {
        return $this->newlyBlocked;
    }

    public function clear(string $key, ?int $now = null): void
    {
        $this->withState(static function (array &$state) use ($key): int {
            unset($state[$key]);
            return 0;
        }, $now ?? time());
    }

    private function withState(callable $change, int $now): int
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Login limiter directory is unavailable.');
        }
        $lock = @fopen($this->directory . DIRECTORY_SEPARATOR . 'attempts.lock', 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Login limiter lock is unavailable.');
        }
        $temp = null;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Login limiter lock failed.');
            }

            $path = $this->directory . DIRECTORY_SEPARATOR . 'attempts.json';
            $state = [];
            if (is_file($path)) {
                $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
                if ($raw === false || strlen($raw) > self::MAX_BYTES) {
                    throw new RuntimeException('Login limiter state is unreadable.');
                }
                $state = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($state) || count($state) > self::MAX_ENTRIES) {
                    throw new RuntimeException('Login limiter state is invalid.');
                }
                foreach ($state as $key => $record) {
                    if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/D', $key)
                        || !is_array($record) || !is_int($record['count'] ?? null)
                        || !is_int($record['until'] ?? null) || $record['count'] < 1) {
                        throw new RuntimeException('Login limiter entry is invalid.');
                    }
                    if ($record['until'] <= $now) {
                        unset($state[$key]);
                    }
                }
            }
            $before = $state;
            $result = $change($state);
            if ($state === $before) {
                // Repeated denied attempts must not amplify disk writes.
                return $result;
            }
            $payload = json_encode((object) $state, JSON_THROW_ON_ERROR);
            $temp = tempnam($this->directory, 'attempts-');
            if ($temp === false || file_put_contents($temp, $payload) !== strlen($payload)
                || !@rename($temp, $path)) {
                throw new RuntimeException('Login limiter state could not be saved.');
            }
            $temp = null;
            return $result;
        } finally {
            if (is_string($temp) && is_file($temp)) {
                @unlink($temp);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
