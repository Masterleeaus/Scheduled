<?php
declare(strict_types=1);

/* Shared by pgsql_native_booking.php and its race worker. Not a test on its own. */

$root = dirname(__DIR__, 3);
require_once $root.'/core/app/Booking/Database/CanonicalCompanyTransaction.php';
require_once $root.'/core/app/Booking/Native/BookingError.php';
require_once $root.'/core/app/Booking/Native/SlotPlanner.php';
require_once $root.'/core/app/Booking/Native/NativeBookingEngine.php';

const NATIVE_BOOKING_PROBE_ROLE = 'scheduled_booking_rls_probe';

function nb_connect(): PDO
{
    foreach (['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $k) {
        if (getenv($k) === false) {
            fwrite(STDERR, "Set DB_CONNECTION=pgsql and the DB_* settings. Missing settings are a failure, not a skip.\n");
            exit(1);
        }
    }
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT') ?: '5432', getenv('DB_DATABASE'));
    $pdo = new PDO($dsn, (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // A superuser ignores row level security, so run as an ordinary role when connected as one.
    if ((bool) $pdo->query('SELECT rolsuper FROM pg_roles WHERE rolname = current_user')->fetchColumn()) {
        $pdo->exec('SET ROLE '.NATIVE_BOOKING_PROBE_ROLE);
    }
    return $pdo;
}
