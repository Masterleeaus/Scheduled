<?php
declare(strict_types=1);

/* Slot arithmetic for the native booking core (Scheduled #58). No database needed. */

require __DIR__.'/../core/app/Booking/Native/BookingError.php';
require __DIR__.'/../core/app/Booking/Native/SlotPlanner.php';

use App\Booking\Native\BookingError;
use App\Booking\Native\SlotPlanner as P;

$fail = 0;
$ok = static function (bool $c, string $label) use (&$fail): void {
    echo ($c ? 'ok   ' : 'FAIL ').$label."\n";
    if (!$c) {
        $fail++;
    }
};
$svc = ['id' => 7, 'duration_minutes' => 30, 'slot_interval_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'capacity' => 1];
$fmt = static fn (array $starts, string $tz): array => array_map(static fn (int $t): string => substr(P::format($t, $tz), 11), $starts);
$mel = 'Australia/Melbourne';

$spring = P::slots('2027-10-03', $mel, [['opens' => '01:00', 'closes' => '05:00']], $svc, [], 0);
$ok($fmt($spring, $mel) === ['01:00:00+10:00', '01:30:00+10:00', '03:00:00+11:00', '03:30:00+11:00', '04:00:00+11:00', '04:30:00+11:00'], 'spring forward: no slots in the skipped hour');
$autumn = P::slots('2027-04-04', $mel, [['opens' => '01:00', 'closes' => '05:00']], $svc, [], 0);
$ok(count($autumn) === 10, 'fall back: the repeated hour adds two slots');
$ok(P::slots('2027-03-01', 'UTC', [['opens' => '09:00', 'closes' => '10:00']], $svc, [], 0) === [strtotime('2027-03-01T09:00Z'), strtotime('2027-03-01T09:30Z')], 'plain day in UTC');

$busySame = [['from' => strtotime('2027-03-01T09:00Z'), 'until' => strtotime('2027-03-01T09:30Z'), 'service_id' => 7]];
$ok(P::slots('2027-03-01', 'UTC', [['opens' => '09:00', 'closes' => '10:00']], $svc, $busySame, 0) === [strtotime('2027-03-01T09:30Z')], 'a booking of the same service fills a capacity-1 slot');
$ok(count(P::slots('2027-03-01', 'UTC', [['opens' => '09:00', 'closes' => '10:00']], ['capacity' => 2] + $svc, $busySame, 0)) === 2, 'capacity 2 leaves room for a second customer');
$busyOther = [['from' => strtotime('2027-03-01T09:00Z'), 'until' => strtotime('2027-03-01T09:30Z'), 'service_id' => 8]];
$ok(count(P::slots('2027-03-01', 'UTC', [['opens' => '09:00', 'closes' => '10:00']], ['capacity' => 2] + $svc, $busyOther, 0)) === 1, 'a different service always blocks, whatever the capacity');
$off = [['from' => strtotime('2027-03-01T09:15Z'), 'until' => strtotime('2027-03-01T09:20Z'), 'service_id' => null]];
$ok(P::slots('2027-03-01', 'UTC', [['opens' => '09:00', 'closes' => '10:00']], $svc, $off, 0) === [strtotime('2027-03-01T09:30Z')], 'time off blocks any slot it touches');
$ok(P::slots('2027-03-01', 'UTC', [['opens' => '09:00', 'closes' => '10:00']], ['buffer_after_minutes' => 15] + $svc, [['from' => strtotime('2027-03-01T09:40Z'), 'until' => strtotime('2027-03-01T10:00Z'), 'service_id' => 7]], 0) === [], 'an after-buffer that reaches the next booking blocks the slot');
$ok(P::slots('2027-03-01', 'UTC', [['opens' => '09:00', 'closes' => '10:00']], $svc, [], strtotime('2027-03-01T09:01Z')) === [strtotime('2027-03-01T09:30Z')], 'slots before the earliest start are left out');

foreach (['2027-02-30', '27-03-01', '2027-3-1', ''] as $bad) {
    try {
        P::assertDate($bad);
        $ok(false, "date $bad refused");
    } catch (BookingError $e) {
        $ok($e->reason === 'invalid_request', "date '$bad' refused");
    }
}
foreach (['2027-03-01 09:00', '2027-03-01T09:00', '2027-03-01T09:00:00+1100', 'tomorrow'] as $bad) {
    try {
        P::parseInstant($bad);
        $ok(false, "time $bad refused");
    } catch (BookingError $e) {
        $ok($e->reason === 'invalid_request', "time '$bad' refused");
    }
}
$ok(P::parseInstant('2027-03-01T09:00:00+11:00') === P::parseInstant('2027-02-28T22:00Z'), 'the same instant in two offsets parses the same');
try {
    P::zone('Mars/Olympus');
    $ok(false, 'unknown time zone refused');
} catch (BookingError $e) {
    $ok(true, 'unknown time zone refused');
}

echo $fail === 0 ? "PASS: native booking slot planner\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
