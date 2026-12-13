<?php

namespace App\Console\Commands;

use App\Admin;
use App\Support\Install\PostgresSeedImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-step, repeatable PostgreSQL install for unified mode (#49):
 *
 *   php artisan scheduled:install
 *
 * 1. takes a PostgreSQL advisory lock, so two installs cannot run at once,
 * 2. runs every pending migration,
 * 3. loads the bundled site content only when the site has none yet,
 * 4. writes storage/installed, which opens the site to visitors.
 *
 * Running it again is safe: it only applies new migrations and leaves content alone. It never creates
 * logins; it says when the built-in administrator still has to be made with scheduled:create-admin.
 */
class InstallPostgresSite extends Command
{
    private const LOCK_KEY = 7342010049;

    protected $signature = 'scheduled:install {--dump= : Path to the bundled SQL dump (default installer/database.sql)}';

    protected $description = 'Install or update Scheduled on PostgreSQL (migrate, load site content once, mark installed)';

    public function handle(): int
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            $this->error('This command is for PostgreSQL. Set DB_CONNECTION=pgsql.');
            return 2;
        }

        $locked = (bool) $db->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [self::LOCK_KEY])->locked;
        if (! $locked) {
            $this->error('Another install is running on this database. Try again when it has finished.');
            return 1;
        }

        try {
            $this->line('Running migrations...');
            if ($this->call('migrate', ['--force' => true]) !== 0) {
                $this->error('Migrations failed. The site was not marked installed.');
                return 1;
            }

            if ((int) $db->table('languages')->count() === 0) {
                $dump = (string) ($this->option('dump') ?: dirname(base_path()).'/installer/database.sql');
                $result = (new PostgresSeedImporter($db->getPdo()))->import($dump);
                $this->info(sprintf(
                    'Loaded %d rows of site content into %d tables. Cleared %d vendor credential rows; online payment gateways are off until you add your own keys.',
                    $result['rows'], $result['tables'], $result['scrubbed_credentials']
                ));
            } else {
                $this->line('Site content is already present, so it was left as it is.');
            }

            $marker = storage_path('installed');
            if (! is_file($marker) && file_put_contents($marker, gmdate('c')."\n") === false) {
                $this->error('Could not write '.$marker.'. Check that the storage folder is writable.');
                return 1;
            }
            $this->info('Scheduled is installed.');

            if (! Admin::whereNull('role_id')->where('status', 1)->exists()) {
                $this->warn('There is no administrator yet. Create one with: php artisan scheduled:create-admin <username> <email>');
            }
            return 0;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return 1;
        } finally {
            $db->selectOne('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
        }
    }
}
