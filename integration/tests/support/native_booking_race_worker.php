<?php
declare(strict_types=1);

/* One racing customer: argv = company, service, staff, starts_at, key, start-at (unix float), clock. Prints a JSON result. */

require __DIR__.'/native_booking_common.php';

[, $company, $service, $staff, $startsAt, $key, $goAt, $clock] = $argv;
$pdo = nb_connect();
$engine = new App\Booking\Native\NativeBookingEngine($pdo, static fn (): int => (int) $clock);
while (microtime(true) < (float) $goAt) {
    usleep(500);
}
try {
    $b = $engine->commit($company, [
        'service_id' => (int) $service, 'staff_id' => (int) $staff, 'starts_at' => $startsAt,
        'idempotency_key' => $key, 'customer' => ['name' => 'Racer '.$key, 'email' => $key.'@example.test'],
    ]);
    echo json_encode(['ok' => true, 'id' => $b['id']]);
} catch (App\Booking\Native\BookingError $e) {
    echo json_encode(['ok' => false, 'reason' => $e->reason]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'reason' => 'error', 'class' => get_class($e)]);
}
