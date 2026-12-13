<?php
declare(strict_types=1);

/*
 * PostgreSQL install smoke test (Scheduled #15, #49, #76).
 *
 * Boots the real Laravel app against a PostgreSQL database that was prepared with:
 *   php artisan migrate --force
 *   php artisan scheduled:seed-postgres
 * then sends HTTP requests through the HTTP kernel and checks the status codes:
 *   - every public page and every detail page type renders (200),
 *   - the removed public /backup address is a 404 and admin backup needs a login,
 *   - every parameter-free admin page renders for a signed-in admin.
 *
 * Needs DB_CONNECTION=pgsql and the DB_* settings in the environment. Uses a
 * throwaway storage folder and a throwaway admin row that it deletes at the end.
 *
 * Run: php integration/tests/pgsql_install_smoke.php
 */

putenv('APP_RUNNING_IN_CONSOLE=false');
$_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';
foreach (['SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array', 'APP_DEBUG' => 'false'] as $key => $value) {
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

$storage = sys_get_temp_dir().'/scheduled-pgsql-smoke-'.bin2hex(random_bytes(4));
foreach (['framework/views', 'framework/sessions', 'framework/cache/data', 'logs', 'app'] as $dir) {
    mkdir($storage.'/'.$dir, 0700, true);
}
touch($storage.'/installed');
$app->useStoragePath($storage);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));

/** @var Illuminate\Contracts\Http\Kernel $kernel */
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

$failures = [];
$checked = 0;
$admin = null;

$request = static function (string $method, string $path, ?object $asAdmin = null) use ($app, $kernel): int {
    $guard = $app['auth']->guard('admin');
    if ($asAdmin !== null) {
        $guard->setUser($asAdmin);
    } else {
        $guard->forgetUser();
    }
    $req = Illuminate\Http\Request::create('http://localhost'.$path, $method);
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);
    return $res->getStatusCode();
};
$expect = static function (string $method, string $path, array $allowed, ?object $asAdmin = null) use ($request, &$failures, &$checked): void {
    $checked++;
    $status = $request($method, $path, $asAdmin);
    if (! in_array($status, $allowed, true)) {
        $failures[] = sprintf('%s %s -> %d (expected %s)', $method, $path, $status, implode('/', $allowed));
    }
};

try {
    $db = Illuminate\Support\Facades\DB::connection();
    if ((int) $db->table('languages')->count() < 1) {
        throw new RuntimeException('No languages: run php artisan scheduled:seed-postgres first.');
    }
    $lang = (string) $db->table('languages')->where('is_default', 1)->value('code');

    // Issue #76: the old public backup address is gone; admin backup needs a login.
    $expect('GET', '/backup', [404]);
    $expect('GET', '/admin/backup', [302]);
    $expect('POST', '/admin/backup/store', [419, 302]);

    // Every public listing page the seeded permalinks register.
    $expect('GET', '/', [200]);
    foreach ($db->table('permalinks')->where('details', 0)->pluck('permalink', 'type') as $type => $permalink) {
        if ($type === 'admin_login') {
            $expect('GET', '/'.$permalink, [200]);
            continue;
        }
        $expect('GET', '/'.$permalink, $type === 'product_checkout' ? [302] : [200]);
    }

    // One detail page of each content type.
    $details = [
        'service_details' => 'services', 'portfolio_details' => 'portfolios', 'product_details' => 'products',
        'blog_details' => 'blogs', 'course_details' => 'courses', 'event_details' => 'events',
        'career_details' => 'jobs', 'knowledgebase_details' => 'articles', 'cause_details' => 'donations',
    ];
    $prefixes = $db->table('permalinks')->where('details', 1)->pluck('permalink', 'type');
    foreach ($details as $type => $table) {
        $row = $db->table($table)->orderBy('id')->first(['id', 'slug']);
        if ($row !== null && isset($prefixes[$type])) {
            $expect('GET', '/'.$prefixes[$type].'/'.rawurlencode((string) $row->slug).'/'.$row->id, [200]);
        }
    }
    $page = $db->table('pages')->orderBy('id')->value('slug');
    if ($page !== null) {
        $expect('GET', '/'.rawurlencode((string) $page), [200]);
    }

    // Every parameter-free admin page, signed in as a throwaway super admin.
    $adminModel = App\Admin::class;
    $admin = $adminModel::create([
        'username' => 'pgsql_smoke_'.bin2hex(random_bytes(4)),
        'email' => 'pgsql-smoke@example.invalid',
        'first_name' => 'Smoke', 'last_name' => 'Test',
        'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
        'status' => 1, 'role_id' => null,
    ]);
    $skip = '/logout|download|export|backup\/store|clear|cache|generate|update|cronjob|install/i';
    $adminPages = 0;
    foreach ($app['router']->getRoutes() as $route) {
        $uri = $route->uri();
        if (! str_starts_with($uri, 'admin') || ! in_array('GET', $route->methods(), true)
            || str_contains($uri, '{') || preg_match($skip, $uri)) {
            continue;
        }
        $adminPages++;
        // 404 is a valid answer for pages behind a feature switch the seed leaves off.
        $expect('GET', '/'.$uri.'?language='.rawurlencode($lang), [200, 302, 404], $admin);
    }
    if ($adminPages < 100) {
        $failures[] = 'expected at least 100 admin pages, found '.$adminPages;
    }
} catch (Throwable $e) {
    $failures[] = 'smoke test stopped: '.get_class($e).': '.$e->getMessage();
} finally {
    if ($admin !== null) {
        $admin->delete();
    }
}

$log = glob($storage.'/logs/*.log') ?: [];
foreach ($log as $file) {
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
echo "PASS pgsql_install_smoke ({$checked} requests)\n";
