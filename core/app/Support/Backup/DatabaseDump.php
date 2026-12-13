<?php

namespace App\Support\Backup;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Writes a plain SQL dump of the configured database to a private file.
 *
 * The password goes to the dump tool through its environment (PGPASSWORD / MYSQL_PWD), never on the
 * command line, and arguments are passed as an array, so nothing is interpreted by a shell.
 */
final class DatabaseDump
{
    public const FILENAME_PATTERN = '/^[a-f0-9]{32}\.sql$/';

    public static function directory(): string
    {
        return storage_path('app/backups');
    }

    public static function newFilename(): string
    {
        return bin2hex(random_bytes(16)).'.sql';
    }

    /** Path for a name this class generated; anything else is refused. */
    public static function path(string $filename): string
    {
        if (! preg_match(self::FILENAME_PATTERN, $filename)) {
            throw new RuntimeException('Invalid backup file name.');
        }
        return self::directory().DIRECTORY_SEPARATOR.$filename;
    }

    /** The file's path when the name is valid and the file exists, otherwise null. */
    public static function existingPath(string $filename): ?string
    {
        if (! preg_match(self::FILENAME_PATTERN, $filename)) {
            return null;
        }
        $path = self::directory().DIRECTORY_SEPARATOR.$filename;
        return is_file($path) ? $path : null;
    }

    /**
     * @return array{0: list<string>, 1: array<string,string>} command and extra environment
     */
    public static function command(string $connection, array $config, string $target): array
    {
        $driver = $config['driver'] ?? $connection;
        if ($driver === 'pgsql') {
            return [[
                'pg_dump', '--no-owner', '--no-privileges', '--format=plain',
                '--host='.($config['host'] ?? '127.0.0.1'),
                '--port='.($config['port'] ?? '5432'),
                '--username='.($config['username'] ?? ''),
                '--file='.$target,
                (string) ($config['database'] ?? ''),
            ], ['PGPASSWORD' => (string) ($config['password'] ?? '')]];
        }
        if ($driver === 'mysql') {
            return [[
                'mysqldump', '--single-transaction', '--routines',
                '--host='.($config['host'] ?? '127.0.0.1'),
                '--port='.($config['port'] ?? '3306'),
                '--user='.($config['username'] ?? ''),
                '--result-file='.$target,
                (string) ($config['database'] ?? ''),
            ], ['MYSQL_PWD' => (string) ($config['password'] ?? '')]];
        }
        throw new RuntimeException('Backups are not supported for the '.$driver.' driver.');
    }

    public static function toFile(string $connection, string $target): void
    {
        $dir = dirname($target);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the backup folder.');
        }
        [$command, $env] = self::command($connection, (array) config('database.connections.'.$connection), $target);
        $process = new Process($command, null, $env, null, 600);
        $process->mustRun();
        @chmod($target, 0600);
        if (! is_file($target) || filesize($target) === 0) {
            throw new RuntimeException('The dump tool wrote no data.');
        }
    }
}
