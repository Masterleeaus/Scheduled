<?php

namespace App\Console\Commands;

use App\Support\Install\PostgresSeedImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads site content only. Most installs use php artisan scheduled:install, which runs this step
 * once. Manual steps:
 *   php artisan migrate --force
 *   php artisan scheduled:seed-postgres
 *
 * Loads the bundled site content (settings, languages, menus, pages, demo
 * content) from installer/database.sql into a freshly migrated PostgreSQL
 * database. Never seeds login accounts. Refuses a database that already has
 * site content, so it cannot overwrite a live site.
 */
class SeedPostgresSite extends Command
{
    protected $signature = 'scheduled:seed-postgres {--dump= : Path to the bundled SQL dump (default installer/database.sql)}';

    protected $description = 'Load the bundled site content into a freshly migrated PostgreSQL database';

    public function handle(): int
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('This command is for PostgreSQL. Set DB_CONNECTION=pgsql.');
            return 2;
        }
        $dump = (string) ($this->option('dump') ?: dirname(base_path()).'/installer/database.sql');
        try {
            $result = (new PostgresSeedImporter(DB::connection()->getPdo()))->import($dump);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $this->info(sprintf(
            'Seeded %d rows into %d tables. Skipped %d demo login rows and %d migration-ledger rows. Cleared %d vendor credential rows; online payment gateways are off until you add your own keys.',
            $result['rows'], $result['tables'], $result['skipped_identity_rows'], $result['skipped_ledger_rows'], $result['scrubbed_credentials']
        ));
        $this->line('No admin account was created. Create one with: php artisan scheduled:create-admin <username> <email>');
        return 0;
    }
}
