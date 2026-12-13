<?php
declare(strict_types=1);

/*
 * One-step PostgreSQL install (Scheduled #49).
 *
 * Creates a throwaway empty database next to the one in DB_DATABASE, then proves that:
 *   - before install, / redirects to /install and /install explains the command (503),
 *   - `php artisan scheduled:install` migrates, loads site content and writes storage/installed,
 *   - running it again changes nothing and succeeds,
 *   - `php artisan scheduled:create-admin` makes a built-in administrator who can sign in,
 *     and refuses a duplicate,
 *   - after install, /install redirects to the home page.
 * The throwaway database and the install marker are removed at the end.
 *
 * Needs DB_CONNECTION=pgsql and DB_* settings for a role that may create databases.
 *
 * Run: php integration/tests/pgsql_install_command.php
 */

if (getenv('DB_CONNECTION') !== 'pgsql') {
    fwrite(STDERR, "Set DB_CONNECTION=pgsql and the DB_* settings. Missing settings are a failure, not a skip.\n");
    exit(1);
}
$core = dirname(__DIR__, 2).'/core';
$fresh = 'scheduled_install_'.bin2hex(random_bytes(4));
$dsn = static fn (string $db): string => sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '5432', $db);
$admin = new PDO($dsn((string) getenv('DB_DATABASE')), (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE '.$fresh);

$marker = $core.'/storage/installed';
$markerExisted = is_file($marker);
$failures = [];
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (! $ok) {
        $failures[] = $what;
    }
};
$env = array_merge(getenv(), ['DB_DATABASE' => $fresh, 'CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array']);
if (! isset($env['APP_KEY'])) {
    $env['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
}
$artisan = static function (array $args, ?string $stdin = null) use ($core, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY, 'artisan'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $core, $env);
    fwrite($pipes[0], (string) $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out];
};
$http = static function (string $path, bool $installed) use ($core, $env): Symfony\Component\HttpFoundation\Response {
    // A separate PHP process per request, so each boot sees the install state as it is now.
    $script = '$app = require "bootstrap/app.php"; $s = sys_get_temp_dir()."/sched-inst-".bin2hex(random_bytes(4));'
        .'foreach (["framework/views","framework/sessions","framework/cache/data","logs","app"] as $d) mkdir("$s/$d", 0700, true);'
        .($installed ? 'touch("$s/installed");' : '')
        .'$app->useStoragePath($s); $app->instance("request", Illuminate\Http\Request::create("http://localhost/"));'
        .'$k = $app->make(Illuminate\Contracts\Http\Kernel::class); $r = $k->handle(Illuminate\Http\Request::create("http://localhost'.$path.'"));'
        .'echo json_encode([$r->getStatusCode(), $r->headers->get("Location"), $r->getContent()]); exec("rm -rf ".escapeshellarg($s));';
    $proc = proc_open([PHP_BINARY, '-r', 'require "vendor/autoload.php"; '.$script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $core,
        array_merge($env, ['APP_RUNNING_IN_CONSOLE' => 'false']));
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    [$status, $location, $body] = json_decode($out, true) ?: [0, null, ''];
    return new Symfony\Component\HttpFoundation\Response((string) $body, (int) $status, $location ? ['Location' => $location] : []);
};

require $core.'/vendor/autoload.php';

try {
    if ($markerExisted) {
        rename($marker, $marker.'.bak-install-test');
    }

    $res = $http('/', false);
    $check($res->getStatusCode() === 302 && str_ends_with((string) $res->headers->get('Location'), '/install'), 'before install, / should redirect to /install');
    $res = $http('/install', false);
    $check($res->getStatusCode() === 503 && str_contains($res->getContent(), 'php artisan scheduled:install'), 'before install, /install should explain the command');

    [$rc, $out] = $artisan(['scheduled:install']);
    $check($rc === 0 && str_contains($out, 'Loaded') && str_contains($out, 'Scheduled is installed.'), "first install should succeed: rc=$rc");
    $check(is_file($marker), 'install should write storage/installed');
    $check(str_contains($out, 'There is no administrator yet'), 'install should say an administrator is still needed');

    $db = new PDO($dsn($fresh), (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $languages = (int) $db->query('SELECT COUNT(*) FROM languages')->fetchColumn();
    $pages = (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
    $check($languages > 0 && $pages > 0, 'install should load site content');

    [$rc, $out] = $artisan(['scheduled:install']);
    $check($rc === 0 && str_contains($out, 'already present'), "second install should succeed and keep content: rc=$rc");
    $check((int) $db->query('SELECT COUNT(*) FROM languages')->fetchColumn() === $languages
        && (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pages, 'second install must not duplicate content');

    $password = 'Install-test-'.bin2hex(random_bytes(8));
    [$rc, $out] = $artisan(['scheduled:create-admin', 'owner', 'owner@example.invalid', '--password-stdin'], $password);
    $check($rc === 0 && ! str_contains($out, $password), "create-admin should succeed without echoing the password: rc=$rc");
    $row = $db->query("SELECT role_id, status, password FROM admins WHERE username = 'owner'")->fetch(PDO::FETCH_ASSOC);
    $check(is_array($row) && $row['role_id'] === null && (int) $row['status'] === 1 && password_verify($password, (string) $row['password']),
        'the new admin should be the active built-in administrator with that password');
    [$rc] = $artisan(['scheduled:create-admin', 'owner', 'other@example.invalid']);
    $check($rc === 1, 'a duplicate username should be refused');
    [$rc] = $artisan(['scheduled:create-admin', 'owner2', 'owner2@example.invalid', '--password-stdin'], 'short');
    $check($rc === 2, 'a short password should be refused');
    [$rc, $out] = $artisan(['scheduled:install']);
    $check($rc === 0 && ! str_contains($out, 'There is no administrator yet'), 'install should stop asking for an administrator once one exists');

    $res = $http('/install', true);
    $check($res->getStatusCode() === 302 && ! str_ends_with((string) $res->headers->get('Location'), '/install'), 'after install, /install should send visitors on');
    $db = null;
} catch (Throwable $e) {
    $failures[] = 'test stopped: '.get_class($e).': '.$e->getMessage();
} finally {
    @unlink($marker);
    if ($markerExisted) {
        rename($marker.'.bak-install-test', $marker);
    }
    $admin->exec('DROP DATABASE IF EXISTS '.$fresh.' WITH (FORCE)');
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures)."\n");
    exit(1);
}
echo "PASS pgsql_install_command ({$checks} checks)\n";
