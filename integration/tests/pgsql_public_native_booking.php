<?php
declare(strict_types=1);

/*
 * Public website booking on the native core (Scheduled #46, #47).
 *
 * Boots the real Laravel app against a migrated PostgreSQL database and sends requests through the
 * HTTP kernel to prove that:
 *   - only the built-in administrator can link a business to a Central company,
 *   - a tenant owner can switch native booking on only for a verified, active hostname of their own
 *     site, and only once the business is linked,
 *   - a website shows the linked company's services and staff (without Central user ids), free slots,
 *     takes a hold and a booking, and replays the same request safely,
 *   - an unknown host, a switched-off site, an unverified domain and a suspended business all get
 *     404 booking_not_available, and one website never sees another company's catalogue,
 *   - the public hold ignores a caller's ttl, and each change leaves an audit line.
 *
 * Run: php integration/tests/pgsql_public_native_booking.php
 */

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
$storage = sys_get_temp_dir().'/scheduled-public-booking-'.bin2hex(random_bytes(4));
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
    $role = 'scheduled_public_booking_rls_probe';
    $db->statement("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$role') THEN CREATE ROLE $role NOLOGIN NOSUPERUSER NOBYPASSRLS; END IF; END \$\$");
    $db->statement("GRANT USAGE ON SCHEMA public TO $role");
    $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO $role");
    $db->statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO $role");
    $db->statement("SET ROLE $role");
}

$sessionCookie = (string) config('session.cookie');
$encrypter = $app['encrypter'];
/** Send one request to $host, as $admin on the admin guard when given. */
$send = static function (string $method, string $host, string $path, ?array $json = null, ?object $admin = null) use ($app, $kernel, $sessionCookie, $encrypter) {
    $app['cache']->store()->flush(); // each request is a fresh visitor for the rate limits
    $app['auth']->guard('web')->forgetUser();
    $guard = $app['auth']->guard('admin');
    $admin !== null ? $guard->setUser($admin) : $guard->forgetUser();
    $store = $app['session']->driver();
    $id = Illuminate\Support\Str::random(40);
    $store->setId($id);
    $store->start();
    $store->flush();
    $store->save();
    $cookie = $encrypter->encrypt(Illuminate\Cookie\CookieValuePrefix::create($sessionCookie, $encrypter->getKey()).$id, false);
    $server = ['HTTP_ACCEPT' => 'application/json'];
    $content = null;
    if ($json !== null) {
        $server['CONTENT_TYPE'] = 'application/json';
        $content = json_encode($json);
    }
    $req = Illuminate\Http\Request::create('http://'.$host.$path, $method, [], [$sessionCookie => $cookie], [], $server, $content);
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);
    return $res;
};
$body = static fn ($res): array => json_decode((string) $res->getContent(), true) ?: [];

$A = $uuid();
$B = $uuid();
$tag = bin2hex(random_bytes(4));
$hostA = "book-$tag.alpha-clean.test";
$hostB = "book-$tag.bravo-clean.test";
$hostUnverified = "new-$tag.alpha-clean.test";
$admins = $tenants = $sites = $roles = [];
try {
    $newAdmin = static function (?int $roleId) use (&$admins, $tag): App\Admin {
        $a = new App\Admin();
        $a->forceFill(['role_id' => $roleId, 'username' => 'pubtest_'.$tag.'_'.count($admins), 'email' => 'admin-test@example.invalid',
            'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), 'status' => 1])->save();
        $admins[] = $a;
        return $a;
    };
    $root = $newAdmin(null);
    $roles[] = $roleId = (int) $db->table('roles')->insertGetId(['name' => 'Pages editor '.$tag, 'permissions' => json_encode(['Pages']), 'created_at' => now(), 'updated_at' => now()]);
    $staffAdmin = $newAdmin($roleId);
    $lang = (int) $db->table('languages')->value('id');
    $now = now();
    $newTenant = static function (string $name) use ($db, $now, &$tenants): int {
        $id = (int) $db->table('titan_business_tenants')->insertGetId(['name' => $name, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $tenants[] = $id;
        return $id;
    };
    $newSite = static function (int $tenant, string $slug) use ($db, $now, $lang, &$sites): int {
        $id = (int) $db->table('titan_sites')->insertGetId(['language_id' => $lang, 'slug' => $slug, 'name' => $slug, 'template_key' => 'clean',
            'draft_document' => '{}', 'published' => true, 'tenant_id' => $tenant, 'created_at' => $now, 'updated_at' => $now]);
        $sites[] = $id;
        return $id;
    };
    $domain = static function (int $tenant, int $site, string $host, bool $ready) use ($db, $now): void {
        $db->table('titan_site_domains')->insert(['tenant_id' => $tenant, 'hostname' => $host, 'target_type' => 'site', 'target_id' => $site,
            'verification_token' => bin2hex(random_bytes(16)), 'verified_at' => $ready ? $now : null, 'activated_at' => $ready ? $now : null,
            'created_at' => $now, 'updated_at' => $now]);
    };
    $tA = $newTenant('Alpha Clean '.$tag);
    $tB = $newTenant('Bravo Clean '.$tag);
    $sA = $newSite($tA, 'alpha-'.$tag);
    $sB = $newSite($tB, 'bravo-'.$tag);
    $domain($tA, $sA, $hostA, true);
    $domain($tA, $sA, $hostUnverified, false);
    $domain($tB, $sB, $hostB, true);
    foreach ([[$tA, $root], [$tB, $root]] as [$t, $a]) {
        $db->table('titan_business_memberships')->insert(['tenant_id' => $t, 'admin_id' => $a->id, 'role' => 'owner', 'created_at' => $now, 'updated_at' => $now]);
    }
    $db->table('titan_business_memberships')->insert(['tenant_id' => $tA, 'admin_id' => $staffAdmin->id, 'role' => 'editor', 'created_at' => $now, 'updated_at' => $now]);

    // ---- each company's catalogue ----
    $pdo = $db->getPdo();
    $catalogue = new App\Booking\Native\NativeBookingCatalogue($pdo);
    $setup = static function (string $c, string $service, string $staffName) use ($catalogue): array {
        $loc = $catalogue->createLocation($c, ['name' => 'Base', 'timezone' => 'Australia/Melbourne'])['id'];
        $svc = $catalogue->createService($c, ['location_id' => $loc, 'name' => $service, 'duration_minutes' => 60, 'price_cents' => 12000])['id'];
        $staff = $catalogue->createStaff($c, ['display_name' => $staffName, 'central_user_id' => 'central-user-'.bin2hex(random_bytes(3))])['id'];
        $catalogue->setStaffServices($c, $staff, [$svc]);
        $catalogue->setWeeklyHours($c, $staff, ['location_id' => $loc, 'hours' => [['iso_weekday' => 2, 'opens' => '09:00', 'closes' => '12:00']]]);
        return [$svc, $staff];
    };
    [$svcA, $staffA] = $setup($A, 'End of lease clean', 'Riley');
    [$svcB, $staffB] = $setup($B, 'Carpet steam', 'Jordan');

    // ---- linking and switching on ----
    $res = $send('GET', $hostA, '/titan-booking/v2/catalogue');
    $check($res->getStatusCode() === 404 && ($body($res)['error'] ?? '') === 'booking_not_available', 'a site that has not switched on native booking gets 404 booking_not_available');
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/central-company", ['central_organisation_id' => $A], $staffAdmin);
    $check($res->getStatusCode() === 403, 'an administrator with a role cannot link a business to a Central company (got '.$res->getStatusCode().')');
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/sites/$sA/native-booking", ['hostname' => $hostA, 'enabled' => true], $root);
    $check($res->getStatusCode() === 422 && ($body($res)['error'] ?? '') === 'company_not_linked', 'switching on before the business is linked is refused');
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/central-company", ['central_organisation_id' => 'not-a-uuid'], $root);
    $check($res->getStatusCode() === 422, 'a company id that is not a UUID is refused');
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/central-company", ['central_organisation_id' => strtoupper($A)], $root);
    $check($res->getStatusCode() === 200 && ($body($res)['central_organisation_id'] ?? '') === $A, 'the built-in administrator links Alpha to company A (stored lowercase)');
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tB/central-company", ['central_organisation_id' => $A], $root);
    $check($res->getStatusCode() === 409, 'one Central company cannot be linked to two businesses');
    $send('POST', 'localhost', "/admin/business-tenants/$tB/central-company", ['central_organisation_id' => $B], $root);
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/sites/$sA/native-booking", ['hostname' => $hostA, 'enabled' => true], $staffAdmin);
    $check($res->getStatusCode() === 403, 'a tenant editor cannot switch native booking on');
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/sites/$sA/native-booking", ['hostname' => $hostUnverified, 'enabled' => true], $root);
    $check($res->getStatusCode() === 422 && ($body($res)['error'] ?? '') === 'domain_not_ready', 'an unverified hostname cannot be switched on');
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/sites/$sA/native-booking", ['hostname' => $hostB, 'enabled' => true], $root);
    $check($res->getStatusCode() === 422, "a hostname of another business's site cannot be used");
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/sites/$sB/native-booking", ['hostname' => $hostB, 'enabled' => true], $root);
    $check($res->getStatusCode() === 404, "a site of another business cannot be switched on through this business");
    $res = $send('POST', 'localhost', "/admin/business-tenants/$tA/sites/$sA/native-booking", ['hostname' => strtoupper($hostA).'.', 'enabled' => true], $root);
    $check($res->getStatusCode() === 200 && ($body($res)['hostname'] ?? '') === $hostA, 'the owner switches native booking on for the verified hostname ('.$res->getStatusCode().' '.substr((string) $res->getContent(), 0, 300).')');
    $send('POST', 'localhost', "/admin/business-tenants/$tB/sites/$sB/native-booking", ['hostname' => $hostB, 'enabled' => true], $root);

    // ---- the public website ----
    $res = $send('GET', "nobody-$tag.example.test", '/titan-booking/v2/catalogue');
    $check($res->getStatusCode() === 404, 'an unknown host gets 404');
    $res = $send('GET', $hostUnverified, '/titan-booking/v2/catalogue');
    $check($res->getStatusCode() === 404, 'an unverified domain of the same site gets 404');
    $res = $send('GET', $hostA, '/titan-booking/v2/catalogue');
    $cat = $body($res);
    $check($res->getStatusCode() === 200 && count($cat['services'] ?? []) === 1 && ($cat['services'][0]['name'] ?? '') === 'End of lease clean', "Alpha's website shows Alpha's service only");
    $check(($cat['services'][0]['location']['timezone'] ?? '') === 'Australia/Melbourne' && !str_contains((string) $res->getContent(), 'central-user-'), 'the public catalogue gives the time zone and no Central user id');
    $check($res->headers->get('Cache-Control') !== null && str_contains((string) $res->headers->get('Cache-Control'), 'no-store'), 'public answers are not cached');
    $catB = $body($send('GET', $hostB, '/titan-booking/v2/catalogue'));
    $check(($catB['services'][0]['name'] ?? '') === 'Carpet steam', "Bravo's website shows Bravo's service");

    // ---- the website page itself ----
    $vertical = App\Services\Sites\BusinessVerticals::all();
    $vrow = reset($vertical);
    $template = (string) $vrow['recommended_template'];
    $doc = App\Services\Sites\SiteOnboarding::build($template, ['business_name' => 'Alpha Clean', 'vertical_key' => $vrow['key'], 'tone' => 'friendly', 'generation_mode' => 'manual']);
    $db->table('titan_sites')->where('id', $sA)->update(['template_key' => $template, 'published_document' => App\Services\Sites\SiteDocument::encode($doc), 'published' => true]);
    $page = $send('GET', $hostA, "/sites/$lang/alpha-$tag");
    $html = (string) $page->getContent();
    $check($page->getStatusCode() === 200 && str_contains($html, 'data-native-booking-widget') && str_contains($html, 'titan-native-booking.js'), "Alpha's website page shows the native booking form (got ".$page->getStatusCode().')');
    $check(!str_contains($html, 'data-titan-booking-widget'), 'the old sidecar booking form is not shown beside it');

    $date = date('Y-m-d', strtotime('next tuesday', strtotime('+14 days')));
    $res = $send('GET', $hostA, "/titan-booking/v2/availability?service_id=$svcA&date=$date");
    $slots = $body($res)['slots'] ?? [];
    $check($res->getStatusCode() === 200 && count($slots) === 5, 'five 60-minute slots between 09:00 and 12:00 (got '.count($slots).')');
    $res = $send('GET', $hostA, "/titan-booking/v2/availability?service_id=$svcB&date=$date");
    $check($res->getStatusCode() === 404, "Alpha's website cannot read Bravo's service");
    $res = $send('GET', $hostA, "/titan-booking/v2/availability?service_id=abc&date=$date");
    $check($res->getStatusCode() === 422, 'a service id that is not a number is refused');

    $start = $slots[0]['starts_at'] ?? '';
    $res = $send('POST', $hostA, '/titan-booking/v2/holds', ['service_id' => $svcA, 'staff_id' => $staffA, 'starts_at' => $start, 'idempotency_key' => 'pub-hold-0001', 'ttl_seconds' => 1800]);
    $hold = $body($res);
    $ttl = isset($hold['expires_at']) ? strtotime($hold['expires_at']) - time() : 0;
    $check($res->getStatusCode() === 201 && $ttl > 500 && $ttl <= 600, 'a public hold lasts the default ten minutes whatever ttl the caller asks for (got '.$ttl.'s)');
    $req = ['hold_id' => $hold['id'] ?? '', 'service_id' => $svcA, 'staff_id' => $staffA, 'starts_at' => $start, 'idempotency_key' => 'pub-book-0001',
        'customer' => ['name' => 'Pat Lee', 'email' => 'pat@example.test']];
    $res = $send('POST', $hostA, '/titan-booking/v2/bookings', $req);
    $booking = $body($res);
    $check($res->getStatusCode() === 201 && ($booking['status'] ?? '') === 'confirmed', 'the customer books the held slot (201)');
    $res = $send('POST', $hostA, '/titan-booking/v2/bookings', $req);
    $check($res->getStatusCode() === 200 && ($body($res)['id'] ?? 'x') === ($booking['id'] ?? 'y'), 'the same request replays the same booking (200)');
    $res = $send('POST', $hostA, '/titan-booking/v2/bookings', ['idempotency_key' => 'pub-book-0002', 'hold_id' => null] + $req);
    $check($res->getStatusCode() === 409 && ($body($res)['error'] ?? '') === 'slot_unavailable', 'the taken slot cannot be booked twice (409)');
    $res = $send('POST', $hostB, '/titan-booking/v2/bookings', ['idempotency_key' => 'pub-book-0003', 'hold_id' => null] + $req);
    $check($res->getStatusCode() === 404, "Bravo's website cannot book Alpha's service");
    $stored = $db->transaction(static function () use ($db, $A, $booking) {
        $db->statement("SELECT set_config('titan.company_id', ?, true)", [$A]);
        return $db->table('booking_bookings')->where('id', $booking['id'] ?? '')->value('company_id');
    });
    $check($stored === $A, 'the booking is stored for company A');

    // ---- switching off ----
    $db->table('titan_business_tenants')->where('id', $tA)->update(['status' => 'suspended']);
    $res = $send('GET', $hostA, '/titan-booking/v2/catalogue');
    $check($res->getStatusCode() === 404, 'a suspended business stops taking public bookings');
    $db->table('titan_business_tenants')->where('id', $tA)->update(['status' => 'active']);
    $send('POST', 'localhost', "/admin/business-tenants/$tA/central-company", ['central_organisation_id' => null], $root);
    $check($db->table('booking_native_sites')->where('site_id', $sA)->value('enabled') == false, 'unlinking the company switches the site off');
    $res = $send('GET', $hostA, '/titan-booking/v2/catalogue');
    $check($res->getStatusCode() === 404, 'an unlinked business stops taking public bookings');
    $check(!str_contains((string) $send('GET', $hostA, "/sites/$lang/alpha-$tag")->getContent(), 'data-native-booking-widget'), 'once unlinked, the website page no longer shows the native booking form');

    // ---- audit ----
    $log = (string) @file_get_contents($storage.'/logs/laravel.log');
    $check(str_contains($log, 'native_booking.tenant_link.set') && str_contains($log, 'native_booking.tenant_link.denied') && str_contains($log, 'native_booking.site.enabled'), 'linking, a refused link and switching on leave audit lines');
    $check(substr_count($log, 'native_booking.public.booking.committed') === 1, 'one public booking leaves one audit line, and a replay adds none');
} catch (Throwable $e) {
    $failures[] = 'unexpected '.get_class($e).': '.$e->getMessage().' @'.$e->getFile().':'.$e->getLine();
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
    if ($sites !== []) {
        $db->table('titan_sites')->whereIn('id', $sites)->delete();
    }
    if ($tenants !== []) {
        $db->table('titan_business_tenants')->whereIn('id', $tenants)->delete();
    }
    foreach ($admins as $a) {
        $a->delete();
    }
    if ($roles !== []) {
        $db->table('roles')->whereIn('id', $roles)->delete();
    }
}

if ($failures !== []) {
    fwrite(STDERR, "FAIL pgsql_public_native_booking\n - ".implode("\n - ", $failures)."\n");
    exit(1);
}
echo "PASS pgsql_public_native_booking ($checks checks)\n";
