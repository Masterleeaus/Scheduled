<?php
declare(strict_types=1);

/*
 * Admin database backup on PostgreSQL (Scheduled #76).
 *
 * Boots the real Laravel app against a migrated PostgreSQL database and sends requests through the
 * HTTP kernel to prove that:
 *   - anonymous requests to the backup actions never run them,
 *   - an admin whose role lacks "Basic Settings" cannot create a backup,
 *   - an admin with a role that has "Basic Settings" still gets 403 (a dump holds every tenant),
 *   - an admin with full access creates a real pg_dump file in the private backups folder,
 *     nothing is written under the public storage folder, and the file downloads by its id,
 *   - a posted file name (path) is ignored, an unknown id is a 404, and a tampered stored name is a 404,
 *   - delete removes the file and the row,
 *   - each action leaves an audit line in the log with the admin's id.
 *
 * CSRF checking is switched off for this test process only, so the POST actions can be reached.
 * Needs DB_CONNECTION=pgsql, the DB_* settings and pg_dump on the PATH.
 *
 * Run: php integration/tests/pgsql_admin_backup.php
 */

putenv('APP_RUNNING_IN_CONSOLE=false');
$_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';
foreach (['SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array', 'APP_DEBUG' => 'false', 'LOG_CHANNEL' => 'single'] as $key => $value) {
    if (getenv($key) === false) {
        putenv("$key=$value");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
}
if (getenv('DB_CONNECTION') !== 'pgsql') {
    fwrite(STDERR, "Set DB_CONNECTION=pgsql and the DB_* settings. Missing settings are a failure, not a skip.\n");
    exit(1);
}
if (getenv('APP_KEY') === false) {
    $key = 'base64:'.base64_encode(random_bytes(32));
    putenv("APP_KEY=$key");
    $_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = $key;
}

$core = dirname(__DIR__, 2).'/core';
require $core.'/vendor/autoload.php';
$app = require $core.'/bootstrap/app.php';

$storage = sys_get_temp_dir().'/scheduled-pgsql-backup-'.bin2hex(random_bytes(4));
foreach (['framework/views', 'framework/sessions', 'framework/cache/data', 'logs', 'app/public'] as $dir) {
    mkdir($storage.'/'.$dir, 0700, true);
}
touch($storage.'/installed');
$app->useStoragePath($storage);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));
$app->bind(App\Http\Middleware\VerifyCsrfToken::class, static function () {
    return new class {
        public function handle($request, Closure $next)
        {
            return $next($request);
        }
    };
});

/** @var Illuminate\Contracts\Http\Kernel $kernel */
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

$failures = [];
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (! $ok) {
        $failures[] = $what;
    }
};
$send = static function (string $method, string $path, array $params = [], ?object $asAdmin = null) use ($app, $kernel) {
    $guard = $app['auth']->guard('admin');
    $asAdmin !== null ? $guard->setUser($asAdmin) : $guard->forgetUser();
    $req = Illuminate\Http\Request::create('http://localhost'.$path, $method, $params);
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);
    return $res;
};
$backupFiles = static fn (): array => glob($storage.'/app/backups/*.sql') ?: [];

$admins = [];
$roleId = null;
$roleIds = [];
try {
    $db = Illuminate\Support\Facades\DB::connection();
    $db->table('backups')->delete();
    $newAdmin = static function (?int $role) use (&$admins): App\Admin {
        $admin = App\Admin::create([
            'username' => 'backup_test_'.bin2hex(random_bytes(4)),
            'email' => 'backup-test@example.invalid',
            'first_name' => 'Backup', 'last_name' => 'Test',
            'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
            'status' => 1, 'role_id' => $role,
        ]);
        $admins[] = $admin;
        return $admin;
    };
    $roleId = (int) $db->table('roles')->insertGetId([
        'name' => 'backup-test-no-settings', 'permissions' => json_encode(['Dashboard']),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $limited = $newAdmin($roleId);
    $settingsRoleId = (int) $db->table('roles')->insertGetId([
        'name' => 'backup-test-settings', 'permissions' => json_encode(['Dashboard', 'Basic Settings']),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $roleIds[] = $settingsRoleId;
    $settingsAdmin = $newAdmin($settingsRoleId);
    $super = $newAdmin(null);

    // Anonymous: redirected to sign in, nothing runs.
    $check($send('POST', '/admin/backup/store')->getStatusCode() === 302, 'anonymous store should redirect');
    $check($send('POST', '/admin/backup/download', ['id' => 1])->getStatusCode() === 302, 'anonymous download should redirect');
    $check($backupFiles() === [] && $db->table('backups')->count() === 0, 'anonymous store must not create a backup');

    // Admin without "Basic Settings": sent back, nothing runs.
    $check($send('GET', '/admin/backup', [], $limited)->getStatusCode() === 302, 'limited admin should not see the backup page');
    $send('POST', '/admin/backup/store', [], $limited);
    $check($backupFiles() === [] && $db->table('backups')->count() === 0, 'limited admin must not create a backup');

    // Tenant boundary: a role with "Basic Settings" is still not the built-in administrator, and a
    // dump holds every tenant's data, so the backup actions are refused.
    $check($send('GET', '/admin/backup', [], $settingsAdmin)->getStatusCode() === 403, 'role admin with Basic Settings should get 403 on the backup page');
    $check($send('POST', '/admin/backup/store', [], $settingsAdmin)->getStatusCode() === 403, 'role admin with Basic Settings should get 403 on store');
    $check($backupFiles() === [] && $db->table('backups')->count() === 0, 'role admin must not create a backup');

    // Full admin: real dump in the private folder.
    $check($send('GET', '/admin/backup', [], $super)->getStatusCode() === 200, 'full admin should see the backup page');
    $check($send('POST', '/admin/backup/store', [], $super)->getStatusCode() === 302, 'store should redirect back');
    $files = $backupFiles();
    $row = $db->table('backups')->orderByDesc('id')->first();
    $check(count($files) === 1 && $row !== null, 'store should create one backup file and one row');
    $check(glob($storage.'/app/public/*') === [], 'nothing may be written under the public storage folder');
    if ($row !== null && count($files) === 1) {
        $check(basename($files[0]) === $row->filename, 'row should name the file');
        $check(str_contains((string) file_get_contents($files[0], false, null, 0, 4096), 'PostgreSQL database dump'), 'file should be a pg_dump');
        $check((fileperms($files[0]) & 0077) === 0, 'backup file should be readable by its owner only');

        $res = $send('POST', '/admin/backup/download', ['id' => $row->id], $super);
        $check($res->getStatusCode() === 200 && $res instanceof Symfony\Component\HttpFoundation\BinaryFileResponse
            && realpath($res->getFile()->getPathname()) === realpath($files[0]), 'download by id should return the backup file');

        $check($send('POST', '/admin/backup/download', ['filename' => '../../.env'], $super)->getStatusCode() === 404, 'posted file name must be ignored');
        $check($send('POST', '/admin/backup/download', ['id' => $row->id + 1000], $super)->getStatusCode() === 404, 'unknown id should be 404');
        $db->table('backups')->where('id', $row->id)->update(['filename' => '../../installed']);
        $check($send('POST', '/admin/backup/download', ['id' => $row->id], $super)->getStatusCode() === 404, 'tampered stored name should be 404');
        $send('POST', '/admin/backup/'.$row->id.'/delete', [], $super);
        $check(is_file($storage.'/installed'), 'tampered delete must not remove other files');
        $db->table('backups')->insert(['id' => $row->id, 'filename' => $row->filename, 'created_at' => now(), 'updated_at' => now()]);

        $send('POST', '/admin/backup/'.$row->id.'/delete', [], $super);
        $check($backupFiles() === [] && $db->table('backups')->where('id', $row->id)->count() === 0, 'delete should remove the file and the row');
        $check($send('POST', '/admin/backup/'.$row->id.'/delete', [], $super)->getStatusCode() === 404, 'deleting a missing backup should be 404');
    }

    $log = implode('', array_map('file_get_contents', glob($storage.'/logs/*.log') ?: []));
    $check(str_contains($log, 'admin.backup.denied {"admin_id":'.$settingsAdmin->id), 'audit log should record the refused attempt');
    foreach (['created', 'downloaded', 'deleted'] as $action) {
        $check(str_contains($log, 'admin.backup.'.$action.' {"admin_id":'.$super->id), 'audit log should record '.$action.' with the admin id');
    }
} catch (Throwable $e) {
    $failures[] = 'test stopped: '.get_class($e).': '.$e->getMessage();
} finally {
    foreach ($admins as $admin) {
        $admin->delete();
    }
    if ($roleId !== null) {
        $roleIds[] = $roleId;
    }
    if ($roleIds !== []) {
        Illuminate\Support\Facades\DB::table('roles')->whereIn('id', $roleIds)->delete();
    }
    Illuminate\Support\Facades\DB::table('backups')->delete();
}

foreach (glob($storage.'/logs/*.log') ?: [] as $file) {
    foreach (file($file) ?: [] as $line) {
        if (str_contains($line, '.ERROR:') && ! str_contains($line, 'NotFoundHttpException')) {
            $failures[] = 'logged error: '.substr(preg_replace('/\{"(exception|view|userId).*/', '', $line), 0, 240);
        }
    }
}
exec('rm -rf '.escapeshellarg($storage));

if ($failures !== []) {
    fwrite(STDERR, implode("\n", array_unique($failures))."\n");
    exit(1);
}
echo "PASS pgsql_admin_backup ({$checks} checks)\n";
