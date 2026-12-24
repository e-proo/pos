<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use RuntimeException;
use Throwable;

/**
 * One-time credential provisioning for a newly migrated, offline installation.
 */
final class PosInitialAdmin extends BaseCommand
{
    protected $group       = 'Environment';
    protected $name        = 'pos:initial-admin';
    protected $description = 'Replaces the seeded admin password on an explicitly selected empty installation; reads the new password from stdin.';

    public function run(array $params): int
    {
        try {
            $database = getenv('POS_INSTALL_DATABASE');
            if (PHP_SAPI !== 'cli' || $params !== [] || getenv('POS_INSTALL_NEW') !== 'yes' || !is_string($database)
                                   || !preg_match('/\Apos_[a-z0-9_]{1,55}\z/D', $database)) {
                throw new RuntimeException('Explicit fresh-install authorization and database name are required.');
            }
            $password = rtrim(stream_get_contents(STDIN, 1024) ?: '', "\r\n");
            if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') < 12 || strlen($password) > 72
                                                       || preg_match('/[\x00-\x1f\x7f]/', $password) || trim($password) === '' || strcasecmp($password, 'pointofsale') === 0) {
                throw new RuntimeException('New administrator password must contain at least 12 characters and at most 72 UTF-8 bytes.');
            }
            $db = Database::connect('default');
            if (($db->query('SELECT DATABASE() AS selected_database')->getRow()->selected_database ?? null) !== $database) {
                throw new RuntimeException('Connected database does not match the authorized fresh installation.');
            }
            $employees = $db->table('employees')->get()->getResultArray();
            if (count($employees) !== 1 || $employees[0]['username'] !== 'admin' || (int) $employees[0]['person_id'] !== 1 || (int) $employees[0]['deleted'] !== 0) {
                throw new RuntimeException('Only the fresh seeded administrator may be initialized.');
            }

            foreach (['items', 'sales', 'receivings', 'customers', 'suppliers', 'expenses', 'customer_receivables', 'customer_opening_balances', 'customer_collection_receipts'] as $table) {
                if (!$db->tableExists($table) || $db->table($table)->countAllResults() !== 0) {
                    throw new RuntimeException('Installation is not an empty migrated database; administrator was not changed.');
                }
            }
            $current = $employees[0];
            $seeded  = (int) $current['hash_version'] === 2 && password_verify('pointofsale', $current['password']);
            if (!$seeded) {
                throw new RuntimeException('Administrator was already initialized; use the normal password-change workflow.');
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $db->transException(true)->transStart();
            $updated = $db->table('employees')->where(['person_id' => 1, 'username' => 'admin', 'deleted' => 0, 'hash_version' => 2, 'password' => $current['password']])->update(['password' => $hash, 'hash_version' => 2]);
            if (!$updated || $db->affectedRows() !== 1) {
                $db->transRollback();

                throw new RuntimeException('Administrator credential changed concurrently; initialization stopped.');
            }
            $db->transComplete();
            if (!$db->transStatus()) {
                throw new RuntimeException('Administrator initialization failed.');
            }
            $password = '';
            CLI::write('POS initial administrator initialized.', 'green');

            return EXIT_SUCCESS;
        } catch (Throwable $error) {
            // Do not expose SQL, credential data, or internal paths in installer diagnostics.
            CLI::error('POS initial administrator initialization was not confirmed. Check fresh-install input and database before opening the web service.');

            return EXIT_ERROR;
        }
    }
}
