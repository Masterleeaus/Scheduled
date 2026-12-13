<?php
declare(strict_types=1);

/*
 * Native booking core on PostgreSQL (Scheduled #58, #46, #47).
 *
 * Runs against a migrated PostgreSQL database and proves that:
 *   - the eight booking tables have forced row level security,
 *   - availability follows opening hours, buffers, time off, minimum notice and capacity,
 *   - Melbourne's daylight-saving changes give no slots in the skipped hour and two sets in the repeated hour,
 *   - a booking replays safely under the same idempotency key, and a reused key with other details is refused,
 *   - off-grid, out-of-hours and taken times are refused,
 *   - holds block a slot, convert into a booking, and stop blocking once expired,
 *   - cancel uses the version the caller last saw,
 *   - another company can neither see nor book this company's rows, and a bad company id is refused,
 *   - eight customers racing for the last place get exactly one booking.
 *
 * Needs DB_CONNECTION=pgsql and the DB_* settings. When the database user is a superuser (as in CI),
 * the test creates an ordinary role and runs the engine as that role, because a superuser ignores
 * row level security.
 *
 * Run: php integration/tests/pgsql_native_booking.php
 */

use App\Booking\Database\CanonicalCompanyTransaction as Tx;
use App\Booking\Native\BookingError;
use App\Booking\Native\NativeBookingEngine;

require __DIR__.'/support/native_booking_common.php';

if (getenv('DB_CONNECTION') !== 'pgsql') {
    fwrite(STDERR, "Set DB_CONNECTION=pgsql and the DB_* settings. Missing settings are a failure, not a skip.\n");
    exit(1);
}

$failures = 0;
$passes = 0;
function check(bool $ok, string $label): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "ok   $label\n";
    } else {
        $failures++;
        echo "FAIL $label\n";
    }
}
function refused(callable $fn, string $reason, string $label): void
{
    try {
        $fn();
        check(false, $label.' (no error)');
    } catch (BookingError $e) {
        check($e->reason === $reason, $label.($e->reason === $reason ? '' : ' (got '.$e->reason.')'));
    }
}
function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

// ---- role for row level security -------------------------------------------------------
$dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT') ?: '5432', getenv('DB_DATABASE'));
$admin = new PDO($dsn, (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tables = ['booking_locations', 'booking_services', 'booking_staff', 'booking_staff_services',
    'booking_weekly_hours', 'booking_time_off', 'booking_holds', 'booking_bookings'];
if ((bool) $admin->query('SELECT rolsuper FROM pg_roles WHERE rolname = current_user')->fetchColumn()) {
    $role = NATIVE_BOOKING_PROBE_ROLE;
    $admin->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$role') THEN CREATE ROLE $role NOLOGIN NOSUPERUSER NOBYPASSRLS; END IF; END \$\$");
    $admin->exec('GRANT USAGE ON SCHEMA public TO '.$role);
    $admin->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON '.implode(', ', $tables).' TO '.$role);
    $admin->exec('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO '.$role);
}
$forced = $admin->query("SELECT count(*) FROM pg_class WHERE relkind = 'r' AND relrowsecurity AND relforcerowsecurity AND relname IN ('".implode("','", $tables)."')")->fetchColumn();
check((int) $forced === 8, 'all 8 booking tables have forced row level security');

$pdo = nb_connect();
$clock = strtotime('2027-01-01T00:00:00Z');
$engine = new NativeBookingEngine($pdo, static function () use (&$clock): int { return $clock; });

// ---- fixtures ----------------------------------------------------------------------------
$A = uuid4();
$B = uuid4();
function seed(PDO $pdo, string $company, callable $fn): array
{
    return Tx::run($pdo, $company, static function (PDO $db) use ($company, $fn): array {
        $ins = static function (string $sql, array $p) use ($db, $company): int {
            $st = $db->prepare($sql.' RETURNING id');
            $st->execute(['c' => $company] + $p);
            return (int) $st->fetchColumn();
        };
        $exec = static function (string $sql, array $p) use ($db, $company): void {
            $db->prepare($sql)->execute(['c' => $company] + $p);
        };
        return $fn($ins, $exec);
    });
}
$fx = seed($pdo, $A, static function (callable $ins, callable $exec): array {
    $loc = $ins("INSERT INTO booking_locations (company_id, name, timezone, created_at, updated_at) VALUES (:c, 'Richmond', 'Australia/Melbourne', now(), now())", []);
    $svc = $ins("INSERT INTO booking_services (company_id, location_id, name, duration_minutes, slot_interval_minutes, buffer_after_minutes, price_cents, created_at, updated_at)
        VALUES (:c, :l, 'Deep clean', 60, 30, 15, 9900, now(), now())", ['l' => $loc]);
    $group = $ins("INSERT INTO booking_services (company_id, location_id, name, duration_minutes, slot_interval_minutes, capacity, created_at, updated_at)
        VALUES (:c, :l, 'Workshop', 60, 60, 3, now(), now())", ['l' => $loc]);
    $short = $ins("INSERT INTO booking_services (company_id, location_id, name, duration_minutes, slot_interval_minutes, created_at, updated_at)
        VALUES (:c, :l, 'Quote visit', 30, 30, now(), now())", ['l' => $loc]);
    $staff = [];
    foreach (['Sam', 'Alex', 'Robin', 'Jordan'] as $name) {
        $staff[] = $ins("INSERT INTO booking_staff (company_id, display_name, created_at, updated_at) VALUES (:c, :n, now(), now())", ['n' => $name]);
    }
    foreach ([[0, $svc], [1, $svc], [2, $group], [3, $short]] as [$i, $s]) {
        $exec('INSERT INTO booking_staff_services (company_id, staff_id, service_id) VALUES (:c, :st, :s)', ['st' => $staff[$i], 's' => $s]);
    }
    for ($d = 1; $d <= 7; $d++) {
        $exec("INSERT INTO booking_weekly_hours (company_id, staff_id, location_id, iso_weekday, opens_at, closes_at) VALUES (:c, :st, :l, :d, '09:00', '12:00')", ['st' => $staff[0], 'l' => $loc, 'd' => $d]);
        $exec("INSERT INTO booking_weekly_hours (company_id, staff_id, location_id, iso_weekday, opens_at, closes_at) VALUES (:c, :st, :l, :d, '09:00', '12:00')", ['st' => $staff[2], 'l' => $loc, 'd' => $d]);
    }
    // Alex works Mondays 09:00 to 10:00 only. Jordan works Sundays 01:00 to 05:00 (daylight-saving tests).
    $exec("INSERT INTO booking_weekly_hours (company_id, staff_id, location_id, iso_weekday, opens_at, closes_at) VALUES (:c, :st, :l, 1, '09:00', '10:00')", ['st' => $staff[1], 'l' => $loc]);
    $exec("INSERT INTO booking_weekly_hours (company_id, staff_id, location_id, iso_weekday, opens_at, closes_at) VALUES (:c, :st, :l, 7, '01:00', '05:00')", ['st' => $staff[3], 'l' => $loc]);
    return ['loc' => $loc, 'svc' => $svc, 'group' => $group, 'short' => $short, 'staff' => $staff];
});
$fxB = seed($pdo, $B, static function (callable $ins, callable $exec): array {
    $loc = $ins("INSERT INTO booking_locations (company_id, name, timezone, created_at, updated_at) VALUES (:c, 'Other', 'Australia/Sydney', now(), now())", []);
    $svc = $ins("INSERT INTO booking_services (company_id, location_id, name, duration_minutes, created_at, updated_at) VALUES (:c, :l, 'Other', 60, now(), now())", ['l' => $loc]);
    return ['loc' => $loc, 'svc' => $svc];
});
[$sam, $alex, $robin, $jordan] = $fx['staff'];
$day = '2027-03-01'; // a Monday, daylight time in Melbourne (+11:00)
$starts = static fn (array $r, int $staff): array => array_values(array_map(static fn ($s) => substr($s['starts_at'], 11), array_filter($r['slots'], static fn ($s) => $s['staff_id'] === $staff)));

// ---- availability -------------------------------------------------------------------------
$av = $engine->availability($A, $fx['svc'], $day);
check($starts($av, $sam) === ['09:00:00+11:00', '09:30:00+11:00', '10:00:00+11:00', '10:30:00+11:00', '11:00:00+11:00'], 'Sam has five 60-minute starts from 09:00 to 11:00, in local time with the +11:00 offset');
check($starts($av, $alex) === ['09:00:00+11:00'], 'Alex has one start inside a one-hour Monday window');
check($av['timezone'] === 'Australia/Melbourne' && $av['contract_version'] === 1, 'availability names the time zone and contract version 1');
check($engine->availability($A, $fx['svc'], '2027-03-02', $alex)['slots'] === [], 'Alex has no slots on a Tuesday');

// ---- commit, replay, idempotency ------------------------------------------------------------
$req = ['service_id' => $fx['svc'], 'staff_id' => $sam, 'starts_at' => '2027-03-01T09:00:00+11:00',
    'idempotency_key' => 'web-0001-abcdef', 'customer' => ['name' => 'Pat Lee', 'email' => 'Pat@Example.test', 'phone' => '+61 400 000 000']];
$b1 = $engine->commit($A, $req);
check($b1['status'] === 'confirmed' && $b1['version'] === 1 && $b1['replayed'] === false, 'booking is confirmed at version 1');
check($b1['starts_at'] === '2027-03-01T09:00:00+11:00' && $b1['ends_at'] === '2027-03-01T10:00:00+11:00' && $b1['price_cents'] === 9900, 'booking keeps the local time, end time and price');
$again = $engine->commit($A, $req + []);
check($again['id'] === $b1['id'] && $again['replayed'] === true, 'the same request with the same key replays the same booking');
$utc = $engine->commit($A, ['starts_at' => '2027-02-28T22:00:00Z'] + $req);
check($utc['id'] === $b1['id'], 'the same instant written in UTC is the same request');
refused(fn () => $engine->commit($A, ['customer' => ['name' => 'Someone Else', 'email' => 'x@example.test']] + $req), 'idempotency_conflict', 'a reused key with different details is refused');
check($starts($engine->availability($A, $fx['svc'], $day), $sam) === ['10:30:00+11:00', '11:00:00+11:00'], 'after 09:00 is booked, its hour and 15-minute buffer remove 09:00, 09:30 and 10:00');

$base = ['service_id' => $fx['svc'], 'staff_id' => $sam, 'customer' => ['name' => 'Kim', 'email' => 'kim@example.test']];
refused(fn () => $engine->commit($A, $base + ['starts_at' => '2027-03-01T10:00:00+11:00', 'idempotency_key' => 'web-0002-taken']), 'slot_unavailable', 'a time inside the buffer is refused');
refused(fn () => $engine->commit($A, $base + ['starts_at' => '2027-03-01T10:40:00+11:00', 'idempotency_key' => 'web-0003-offgrid']), 'slot_unavailable', 'an off-grid time is refused');
refused(fn () => $engine->commit($A, $base + ['starts_at' => '2027-03-01T13:00:00+11:00', 'idempotency_key' => 'web-0004-late']), 'slot_unavailable', 'a time after closing is refused');
refused(fn () => $engine->commit($A, $base + ['starts_at' => '2027-03-01 10:30', 'idempotency_key' => 'web-0005-format']), 'invalid_request', 'a time with no offset is refused');
refused(fn () => $engine->commit($A, ['customer' => ['name' => 'Kim', 'email' => 'not-an-email']] + $base + ['starts_at' => '2027-03-01T10:30:00+11:00', 'idempotency_key' => 'web-0006-email']), 'invalid_request', 'a bad email is refused');
refused(fn () => $engine->commit($A, ['staff_id' => $robin] + $base + ['starts_at' => '2027-03-01T10:30:00+11:00', 'idempotency_key' => 'web-0007-staff']), 'not_found', 'a staff member who does not offer the service is refused');

// ---- company isolation ------------------------------------------------------------------------
refused(fn () => $engine->get($B, $b1['id']), 'not_found', 'another company cannot read the booking');
refused(fn () => $engine->availability($B, $fx['svc'], $day), 'not_found', "another company cannot see this company's service");
refused(fn () => $engine->commit($B, $req), 'not_found', "another company cannot book this company's service");
refused(fn () => $engine->cancel($B, $b1['id'], 1), 'not_found', 'another company cannot cancel the booking');
refused(fn () => $engine->availability('not-a-company', $fx['svc'], $day), 'invalid_request', 'a company id that is not a UUID is refused');
$seen = Tx::run($pdo, $B, static fn (PDO $db): int => (int) $db->query('SELECT count(*) FROM booking_bookings')->fetchColumn());
check($seen === 0, "inside company B's context, an unfiltered query sees none of company A's bookings");
check((int) $pdo->query('SELECT count(*) FROM booking_bookings')->fetchColumn() === 0, 'with no company context, an unfiltered query sees no bookings');
try {
    Tx::run($pdo, $B, static function (PDO $db) use ($A, $fxB): void {
        $db->prepare("INSERT INTO booking_staff (company_id, display_name, created_at, updated_at) VALUES (:c, 'Intruder', now(), now())")->execute(['c' => $A]);
    });
    check(false, "company B cannot write a row for company A");
} catch (PDOException $e) {
    check($e->getCode() === '42501', 'company B cannot write a row for company A (row level security refuses it)');
}

// ---- cancel ------------------------------------------------------------------------------------
refused(fn () => $engine->cancel($A, $b1['id'], 2), 'version_conflict', 'cancel with a stale version is refused');
$c = $engine->cancel($A, $b1['id'], 1);
check($c['status'] === 'cancelled' && $c['version'] === 2, 'cancel at the current version moves the booking to cancelled, version 2');
refused(fn () => $engine->cancel($A, $b1['id'], 2), 'already_cancelled', 'cancelling twice is refused');
check(in_array('09:00:00+11:00', $starts($engine->availability($A, $fx['svc'], $day), $sam), true), 'a cancelled booking frees its slot');

// ---- holds -------------------------------------------------------------------------------------
$h = $engine->hold($A, ['service_id' => $fx['svc'], 'staff_id' => $sam, 'starts_at' => '2027-03-01T10:30:00+11:00', 'idempotency_key' => 'hold-0001-abcdef']);
check($h['released'] === false && $h['expires_at'] === '2027-01-01T00:10:00Z', 'a hold lasts ten minutes by default');
check($engine->hold($A, ['service_id' => $fx['svc'], 'staff_id' => $sam, 'starts_at' => '2027-03-01T10:30:00+11:00', 'idempotency_key' => 'hold-0001-abcdef'])['id'] === $h['id'], 'a repeated hold request returns the same hold');
check(!in_array('10:30:00+11:00', $starts($engine->availability($A, $fx['svc'], $day), $sam), true), 'a held slot is not offered');
refused(fn () => $engine->commit($A, $base + ['starts_at' => '2027-03-01T10:30:00+11:00', 'idempotency_key' => 'web-0008-held']), 'slot_unavailable', 'a held slot cannot be booked without the hold');
$withHold = $engine->commit($A, $base + ['starts_at' => '2027-03-01T10:30:00+11:00', 'idempotency_key' => 'web-0009-hold', 'hold_id' => $h['id']]);
check($withHold['status'] === 'confirmed' && $withHold['hold_id'] === $h['id'], 'the holder books the held slot');
refused(fn () => $engine->commit($A, $base + ['starts_at' => '2027-03-01T10:30:00+11:00', 'idempotency_key' => 'web-0010-reuse', 'hold_id' => $h['id']]), 'hold_invalid', 'a used hold cannot be used again');
$h2 = $engine->hold($A, ['service_id' => $fx['svc'], 'staff_id' => $sam, 'starts_at' => '2027-03-01T09:00:00+11:00', 'idempotency_key' => 'hold-0002-abcdef', 'ttl_seconds' => 60]);
$clock += 61;
refused(fn () => $engine->commit($A, $base + ['starts_at' => '2027-03-01T09:00:00+11:00', 'idempotency_key' => 'web-0011-expired', 'hold_id' => $h2['id']]), 'hold_invalid', 'an expired hold cannot be used');
check(in_array('09:00:00+11:00', $starts($engine->availability($A, $fx['svc'], $day), $sam), true), 'an expired hold stops blocking its slot');
refused(fn () => $engine->hold($A, ['service_id' => $fx['svc'], 'staff_id' => $sam, 'starts_at' => '2027-03-01T09:00:00+11:00', 'idempotency_key' => 'hold-0003-abcdef', 'ttl_seconds' => 7200]), 'invalid_request', 'a hold longer than 30 minutes is refused');

// ---- time off and notice ------------------------------------------------------------------------
Tx::run($pdo, $A, static function (PDO $db) use ($A, $sam): void {
    $db->prepare("INSERT INTO booking_time_off (company_id, staff_id, starts_at, ends_at) VALUES (:c, :s, '2027-03-01T11:00:00+11:00', '2027-03-01T12:00:00+11:00')")->execute(['c' => $A, 's' => $sam]);
});
check(!in_array('11:00:00+11:00', $starts($engine->availability($A, $fx['svc'], $day), $sam), true), 'time off removes the slots it covers');
$saved = $clock;
$clock = strtotime('2027-03-01T09:10:00+11:00');
check($starts($engine->availability($A, $fx['svc'], $day), $alex) === [], 'a slot that has already started is not offered');
$clock = $saved;

// ---- capacity -------------------------------------------------------------------------------------
$g = ['service_id' => $fx['group'], 'staff_id' => $robin, 'starts_at' => '2027-03-01T10:00:00+11:00'];
for ($i = 1; $i <= 3; $i++) {
    $engine->commit($A, $g + ['idempotency_key' => "group-000$i-key", 'customer' => ['name' => "Guest $i", 'email' => "g$i@example.test"]]);
}
refused(fn () => $engine->commit($A, $g + ['idempotency_key' => 'group-0004-key', 'customer' => ['name' => 'Guest 4', 'email' => 'g4@example.test']]), 'slot_unavailable', 'a group session takes its three places and refuses a fourth');

// ---- daylight saving (Australia/Melbourne) -----------------------------------------------------
$spring = $engine->availability($A, $fx['short'], '2027-10-03', $jordan);
check(array_map(static fn ($s) => substr($s['starts_at'], 11), $spring['slots']) === ['01:00:00+10:00', '01:30:00+10:00', '03:00:00+11:00', '03:30:00+11:00', '04:00:00+11:00', '04:30:00+11:00'],
    'when clocks go forward on 3 October 2027, 01:00 to 05:00 has six half-hour slots and none at 02:00 or 02:30');
$autumn = $engine->availability($A, $fx['short'], '2027-04-04', $jordan);
$autumnStarts = array_map(static fn ($s) => substr($s['starts_at'], 11), $autumn['slots']);
check(count($autumnStarts) === 10 && in_array('02:00:00+11:00', $autumnStarts, true) && in_array('02:00:00+10:00', $autumnStarts, true),
    'when clocks go back on 4 April 2027, 01:00 to 05:00 has ten slots, with 02:00 offered once in each offset');
$dst = $engine->commit($A, ['service_id' => $fx['short'], 'staff_id' => $jordan, 'starts_at' => '2027-04-04T02:30:00+10:00', 'idempotency_key' => 'dst-0001-key', 'customer' => ['name' => 'Night Owl', 'email' => 'owl@example.test']]);
check($dst['starts_at'] === '2027-04-04T02:30:00+10:00' && $dst['ends_at'] === '2027-04-04T03:00:00+10:00', 'a booking in the repeated hour keeps its offset');
check(in_array('02:30:00+11:00', array_map(static fn ($s) => substr($s['starts_at'], 11), $engine->availability($A, $fx['short'], '2027-04-04', $jordan)['slots']), true), 'the other 02:30 (in daylight time) is still free');

// ---- race for the last place -----------------------------------------------------------------------
$goAt = microtime(true) + 1.5;
$procs = [];
for ($i = 1; $i <= 8; $i++) {
    $cmd = [PHP_BINARY, __DIR__.'/support/native_booking_race_worker.php', $A, (string) $fx['svc'], (string) $alex,
        '2027-03-08T09:00:00+11:00', sprintf('race-%04d-key', $i), (string) $goAt, (string) $clock];
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes) ?: null;
    $out[$i] = $pipes;
}
$wins = 0;
$losses = 0;
foreach ($procs as $n => $p) {
    $text = stream_get_contents($out[$n + 1][1]);
    $err = stream_get_contents($out[$n + 1][2]);
    proc_close($p);
    $r = json_decode((string) $text, true);
    if (($r['ok'] ?? false) === true) {
        $wins++;
    } elseif (($r['reason'] ?? '') === 'slot_unavailable') {
        $losses++;
    } else {
        echo "     worker $n: $text $err\n";
    }
}
check($wins === 1 && $losses === 7, "eight customers racing for Alex's only Monday slot: one booking, seven refusals (got $wins and $losses)");

// ---- tidy up ----------------------------------------------------------------------------------------
foreach ([$A, $B] as $company) {
    Tx::run($pdo, $company, static function (PDO $db) use ($company): void {
        foreach (['booking_bookings', 'booking_holds', 'booking_time_off', 'booking_weekly_hours', 'booking_staff_services', 'booking_services', 'booking_staff', 'booking_locations'] as $t) {
            $db->prepare("DELETE FROM $t WHERE company_id = :c")->execute(['c' => $company]);
        }
    });
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
