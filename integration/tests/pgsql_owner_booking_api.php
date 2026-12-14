<?php
declare(strict_types=1);

/*
 * Owner booking API on the native core (Scheduled #46, #47, #58).
 *
 * Boots the real Laravel app against a migrated PostgreSQL database and sends requests through the
 * HTTP kernel to prove that:
 *   - anonymous requests are sent to sign in, and a session opened by local login (no Central company)
 *     gets 403 with central_session_required,
 *   - a Central session without the bookings grant gets 403, and a revoked one is ended,
 *   - an owner signed in through Central sets up a location, service, staff member and weekly hours,
 *     sees free slots, books one, replays the same request safely, lists and reads the booking, and
 *     cancels with the version they last saw,
 *   - an owner of another company cannot read the booking or use the first company's location,
 *   - each change leaves an audit line with the company and user.
 *
 * When the database user is a superuser (as in CI), the app's connection switches to an ordinary role
 * for this test, so row level security is in force on the real request path.
 *
 * Run: php integration/tests/pgsql_owner_booking_api.php
 */

// APP_RUNNING_IN_CONSOLE=false makes the app boot as it does behind a web server, so the shared
// layout data ($bs and friends) is there when the owner screen renders.
foreach (['SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array', 'APP_DEBUG' => 'false', 'LOG_CHANNEL' => 'single', 'APP_RUNNING_IN_CONSOLE' => 'false'] as $key => $value) {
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
$storage = sys_get_temp_dir().'/scheduled-owner-booking-'.bin2hex(random_bytes(4));
foreach (['framework/views', 'framework/sessions', 'framework/cache/data', 'logs', 'app/public'] as $dir) {
    mkdir($storage.'/'.$dir, 0700, true);
}
touch($storage.'/installed');
$app->useStoragePath($storage);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));
$app->bind(App\Http\Middleware\VerifyCsrfToken::class, static fn () => new class {
    public function handle($request, Closure $next)
    {
        return $next($request);
    }
});
/** @var Illuminate\Contracts\Http\Kernel $kernel */
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$failures = [];
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures[] = $what;
    }
};
$uuid = static function (): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
};

$db = DB::connection();
if ((bool) $db->selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user')->rolsuper) {
    $role = 'scheduled_owner_api_rls_probe';
    $db->statement("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$role') THEN CREATE ROLE $role NOLOGIN NOSUPERUSER NOBYPASSRLS; END IF; END \$\$");
    $db->statement("GRANT USAGE ON SCHEMA public TO $role");
    $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO $role");
    $db->statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO $role");
    $db->statement("SET ROLE $role");
}

$sessionCookie = (string) config('session.cookie');
$encrypter = $app['encrypter'];
/** Send one request as $user, with $central as the session's Central data (null = local login). */
$send = static function (string $method, string $path, ?array $json = null, ?object $user = null, ?array $central = null) use ($app, $kernel, $sessionCookie, $encrypter) {
    $guard = $app['auth']->guard('web');
    $user !== null ? $guard->setUser($user) : $guard->forgetUser();
    $store = $app['session']->driver();
    $id = Illuminate\Support\Str::random(40);
    $store->setId($id);
    $store->start();
    $store->flush();
    if ($central !== null) {
        $store->put(App\Central\Session\CentralSessionStarter::SESSION_KEY, $central);
    }
    $store->save();
    $cookie = $encrypter->encrypt(Illuminate\Cookie\CookieValuePrefix::create($sessionCookie, $encrypter->getKey()).$id, false);
    $server = ['HTTP_ACCEPT' => 'application/json'];
    $content = null;
    if ($json !== null) {
        $server['CONTENT_TYPE'] = 'application/json';
        $content = json_encode($json);
    }
    $req = Illuminate\Http\Request::create('http://localhost'.$path, $method, [], [$sessionCookie => $cookie], [], $server, $content);
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);
    return $res;
};
$body = static fn ($res): array => json_decode((string) $res->getContent(), true) ?: [];

$users = [];
$A = $uuid();
$B = $uuid();
$subject = 'central-subject-'.bin2hex(random_bytes(4));
$central = static fn (string $org, bool $bookings = true) => [
    'issuer' => 'https://titanzero.pro/oidc', 'subject' => $subject, 'organisation_id' => strtoupper($org), 'role' => 'owner',
    'grants' => ['session:open' => true, 'bookings:read' => $bookings], 'generation' => 0, 'recheck_at' => time() + 600,
];
try {
    $newUser = static function () use (&$users): App\User {
        $u = new App\User();
        $u->forceFill(['username' => 'owner_'.bin2hex(random_bytes(4)), 'email' => 'owner-test@example.invalid',
            'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), 'status' => 1, 'email_verified' => 'yes'])->save();
        $users[] = $u;
        return $u;
    };
    $owner = $newUser();
    $other = $newUser();

    // ---- who may use it ----
    $res = $send('GET', '/user/bookings/catalogue');
    $check(in_array($res->getStatusCode(), [302, 401], true), 'anonymous request is not served (got '.$res->getStatusCode().')');
    $res = $send('GET', '/user/bookings/catalogue', null, $owner);
    $check($res->getStatusCode() === 403 && ($body($res)['error'] ?? '') === 'central_session_required', 'local-login session gets 403 central_session_required');
    $res = $send('GET', '/user/bookings/catalogue', null, $owner, $central($A, false));
    $check($res->getStatusCode() === 403, 'Central session without the bookings grant gets 403');

    // ---- the owner screen ----
    $res = $send('GET', '/user/bookings/manage', null, $owner, $central($A));
    $html = (string) $res->getContent();
    $check($res->getStatusCode() === 200 && str_contains($html, 'id="native-booking-owner"') && str_contains($html, 'titan-native-owner.js'), 'the owner screen loads for a Central session (got '.$res->getStatusCode().')');
    $check(str_contains((string) $res->headers->get('Cache-Control'), 'no-store'), 'the owner screen is not cached');
    $res = $send('GET', '/user/bookings/manage', null, $owner);
    $check($res->getStatusCode() === 200 && str_contains((string) $res->getContent(), 'Sign in through Titan Central') && !str_contains((string) $res->getContent(), 'titan-native-owner.js'), 'a local-login session sees the sign-in note and no booking screen');
    $res = $send('GET', '/user/booking/manage', null, $owner, $central($A));
    $check($res->getStatusCode() === 302 && str_ends_with((string) $res->headers->get('Location'), '/user/bookings/manage'), 'the old booking page sends a Central session to the native screen');

    // ---- set up ----
    $ca = $central($A);
    $res = $send('POST', '/user/bookings/locations', ['name' => 'Richmond', 'timezone' => 'Mars/Base'], $owner, $ca);
    $check($res->getStatusCode() === 422 && $body($res)['error'] === 'invalid_request', 'unknown time zone is refused with 422');
    $res = $send('POST', '/user/bookings/locations', ['name' => 'Richmond', 'timezone' => 'Australia/Melbourne'], $owner, $ca);
    $check($res->getStatusCode() === 201, 'location created (201)');
    $loc = (int) ($body($res)['id'] ?? 0);
    $res = $send('POST', '/user/bookings/services', ['location_id' => $loc, 'name' => 'Deep clean', 'duration_minutes' => 60, 'price_cents' => 9900], $owner, $ca);
    $check($res->getStatusCode() === 201, 'service created (201)');
    $svc = (int) ($body($res)['id'] ?? 0);
    $res = $send('POST', '/user/bookings/staff', ['display_name' => 'Sam'], $owner, $ca);
    $staff = (int) ($body($res)['id'] ?? 0);
    $check($res->getStatusCode() === 201 && $staff > 0, 'staff member created (201)');
    $res = $send('POST', "/user/bookings/staff/$staff/services", ['service_ids' => [$svc]], $owner, $ca);
    $check($res->getStatusCode() === 200 && $body($res)['service_ids'] === [$svc], 'staff member offers the service');
    $res = $send('POST', "/user/bookings/staff/$staff/hours", ['location_id' => $loc, 'hours' => [['iso_weekday' => 1, 'opens' => '09:00', 'closes' => '11:00'], ['iso_weekday' => 1, 'opens' => '10:00', 'closes' => '12:00']]], $owner, $ca);
    $check($res->getStatusCode() === 422, 'overlapping hours on one day are refused');
    $res = $send('POST', "/user/bookings/staff/$staff/hours", ['location_id' => $loc, 'hours' => [['iso_weekday' => 1, 'opens' => '09:00', 'closes' => '11:00']]], $owner, $ca);
    $check($res->getStatusCode() === 200, 'weekly hours set');
    $cat = $body($send('GET', '/user/bookings/catalogue', null, $owner, $ca));
    $check(count($cat['locations'] ?? []) === 1 && count($cat['services'] ?? []) === 1 && ($cat['staff'][0]['weekly_hours'][0]['opens'] ?? '') === '09:00', 'catalogue shows the location, service, staff member and hours');

    // ---- availability and booking ----
    $date = date('Y-m-d', strtotime('next monday', strtotime('+14 days')));
    $res = $send('GET', "/user/bookings/availability?service_id=$svc&date=$date", null, $owner, $ca);
    $slots = $body($res)['slots'] ?? [];
    $check($res->getStatusCode() === 200 && count($slots) === 3, 'three 60-minute slots between 09:00 and 11:00 on a 30-minute grid (got '.count($slots).')');
    $start = $slots[0]['starts_at'] ?? '';
    $req = ['service_id' => $svc, 'staff_id' => $staff, 'starts_at' => $start, 'idempotency_key' => 'owner-api-0001',
        'customer' => ['name' => 'Pat Lee', 'email' => 'pat@example.test']];
    $res = $send('POST', '/user/bookings', $req, $owner, $ca);
    $booking = $body($res);
    $check($res->getStatusCode() === 201 && ($booking['status'] ?? '') === 'confirmed', 'booking committed (201)');
    $res = $send('POST', '/user/bookings', $req, $owner, $ca);
    $check($res->getStatusCode() === 200 && ($body($res)['id'] ?? '') === ($booking['id'] ?? 'x') && $body($res)['replayed'] === true, 'the same request replays the same booking (200)');
    $res = $send('POST', '/user/bookings', ['idempotency_key' => 'owner-api-0002'] + $req, $owner, $ca);
    $check($res->getStatusCode() === 409 && $body($res)['error'] === 'slot_unavailable', 'a second booking for the taken slot is refused (409)');
    $list = $body($send('GET', "/user/bookings?from=$date&to=$date", null, $owner, $ca));
    $check(count($list['bookings'] ?? []) === 1, 'the day list shows the booking');
    $res = $send('GET', '/user/bookings/'.$booking['id'], null, $owner, $ca);
    $check($res->getStatusCode() === 200, 'the booking can be read');

    // ---- another company ----
    $cb = $central($B);
    $res = $send('GET', '/user/bookings/'.$booking['id'], null, $other, $cb);
    $check($res->getStatusCode() === 404, "another company gets 404 for the booking");
    $res = $send('POST', '/user/bookings/services', ['location_id' => $loc, 'name' => 'Sneaky', 'duration_minutes' => 30], $other, $cb);
    $check($res->getStatusCode() === 404, "another company cannot add a service to this company's location");
    $res = $send('POST', '/user/bookings/'.$booking['id'].'/cancel', ['version' => 1], $other, $cb);
    $check($res->getStatusCode() === 404, 'another company cannot cancel the booking');
    $check(($body($send('GET', '/user/bookings/catalogue', null, $other, $cb))['services'] ?? null) === [], "another company's catalogue is empty");

    // ---- cancel ----
    $res = $send('POST', '/user/bookings/'.$booking['id'].'/cancel', ['version' => 5], $owner, $ca);
    $check($res->getStatusCode() === 409 && $body($res)['error'] === 'version_conflict', 'cancel with a stale version is refused (409)');
    $res = $send('POST', '/user/bookings/'.$booking['id'].'/cancel', ['version' => 1], $owner, $ca);
    $check($res->getStatusCode() === 200 && $body($res)['status'] === 'cancelled', 'cancel at the current version succeeds');

    // ---- revoked ----
    $db->table('central_session_revocations')->insert(['central_organisation_id' => $A, 'subject_sha256' => hash('sha256', $subject), 'generation' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $res = $send('GET', '/user/bookings/catalogue', null, $owner, $ca);
    $check($res->getStatusCode() === 302, 'a session that Central revoked is ended (got '.$res->getStatusCode().')');

    // ---- audit ----
    $log = (string) @file_get_contents($storage.'/logs/laravel.log');
    $check(str_contains($log, 'native_booking.booking.committed') && str_contains($log, $A) && str_contains($log, 'native_booking.booking.cancelled'), 'commit and cancel leave audit lines naming the company');
    $check(substr_count($log, 'native_booking.booking.committed') === 1, 'a replay does not add a second audit line');
} catch (Throwable $e) {
    $failures[] = 'unexpected '.get_class($e).': '.$e->getMessage();
} finally {
    $db->statement('RESET ROLE');
    foreach ([$A, $B] as $company) {
        $db->transaction(static function () use ($db, $company): void {
            $db->statement("SELECT set_config('titan.company_id', ?, true)", [$company]);
            foreach (['booking_bookings', 'booking_holds', 'booking_time_off', 'booking_weekly_hours', 'booking_staff_services', 'booking_services', 'booking_staff', 'booking_locations'] as $t) {
                $db->table($t)->where('company_id', $company)->delete();
            }
        });
    }
    $db->table('central_session_revocations')->where('central_organisation_id', $A)->delete();
    foreach ($users as $u) {
        $u->delete();
    }
}

if ($failures !== []) {
    fwrite(STDERR, "FAIL pgsql_owner_booking_api\n - ".implode("\n - ", $failures)."\n");
    exit(1);
}
echo "PASS pgsql_owner_booking_api ($checks checks)\n";
