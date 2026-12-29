<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Throwable;

/**
 * Shared with the signed native backup manager. This is NOT the sales or
 * financial-operation lock: only persistent image mutation and its dependent
 * database commit use it. The same connection must retain the advisory lease.
 */
final class OnlineBackupMediaLock
{
    private const PREFIX = 'epro_pos_media_v1_';

    private static ?BaseConnection $held = null;

    private static function name(BaseConnection $db): string
    {
        return self::PREFIX . md5($db->getDatabase());
    }

    public static function acquire(BaseConnection $db): bool
    {
        if (self::$held !== null) {
            return false;
        }

        try {
            $result = $db->query('SELECT GET_LOCK(?, 0) AS acquired', [self::name($db)]);
            if ($result === false || (int) $result->getRow('acquired') !== 1) {
                return false;
            }
            self::$held = $db;

            return true;
        } catch (Throwable $error) {
            log_message('warning', 'Persistent media lease unavailable ({type}).', ['type' => $error::class]);

            return false;
        }
    }

    public static function release(BaseConnection $db): void
    {
        if (self::$held !== $db) {
            return;
        }
        self::$held = null;

        try {
            $db->query('SELECT RELEASE_LOCK(?)', [self::name($db)]);
        } catch (Throwable $error) {
            log_message('warning', 'Persistent media lease release unconfirmed ({type}).', ['type' => $error::class]);
        }
    }

    /**
     * The native runtime must never publish or remove a file outside this lease.
     */
    public static function assertManagedWriteAllowed(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || !getenv('OSPOS_ENV_DIR')) {
            return;
        }
        $db = self::$held;
        if ($db !== null) {
            $result = $db->query('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS held', [self::name($db)]);
            if ($result !== false && (int) $result->getRow('held') === 1) {
                return;
            }
        }

        throw new RuntimeException('persistent_media_lease_required');
    }
}
