<?php

declare(strict_types=1);

namespace App\Commands;

use App\Database\Seeds\PosDemoSeeder;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Config\Services;
use RuntimeException;
use Throwable;

final class PosDemoSeed extends BaseCommand
{
    protected $group       = 'Database';
    protected $name        = 'pos:demo-seed';
    protected $description = 'Installs synthetic shop fixtures on an explicitly selected local development database.';

    public function run(array $params): int
    {
        try {
            PosDemoSeeder::assertConfigured();
            $db = Database::connect('development');
            PosDemoSeeder::assertConnection($db);
            if (!PosDemoSeeder::usesExistingDatabase() && $db->listTables() === []) {
                $migrations = Services::migrations(null, $db, false);
                if (!$migrations->setNamespace('App')->setGroup('development')->latest('development')) {
                    throw new RuntimeException('Demo migration did not complete. No fixture writes were attempted.');
                }
                $db->resetDataCache();
            }
            Database::seeder('development')->call(PosDemoSeeder::class);

            return EXIT_SUCCESS;
        } catch (Throwable $error) {
            CLI::error($error->getMessage());

            return EXIT_ERROR;
        }
    }
}
