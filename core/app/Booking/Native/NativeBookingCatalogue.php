<?php
declare(strict_types=1);

namespace App\Booking\Native;

use App\Booking\Database\CanonicalCompanyTransaction;

/**
 * Owner set-up for the native booking core: locations, services, staff, weekly hours and time off.
 * Every call runs inside one company's transaction, so row level security and the (company_id, id)
 * foreign keys keep each company to its own rows. Another company's ids read as not_found.
 */
final class NativeBookingCatalogue
{
    public function __construct(private \PDO $pdo)
    {
    }

    public function catalogue(string $companyId): array
    {
        return $this->run($companyId, function (\PDO $db) use ($companyId): array {
            $locations = $this->all($db, 'SELECT id, name, timezone FROM booking_locations WHERE company_id = :c AND archived_at IS NULL ORDER BY id', $companyId);
            $services = $this->all($db, 'SELECT id, location_id, name, duration_minutes, slot_interval_minutes, buffer_before_minutes, buffer_after_minutes,
                min_notice_minutes, capacity, price_cents, currency, version FROM booking_services WHERE company_id = :c AND archived_at IS NULL ORDER BY id', $companyId);
            $staff = $this->all($db, 'SELECT id, display_name, central_user_id FROM booking_staff WHERE company_id = :c AND archived_at IS NULL ORDER BY id', $companyId);
            $links = $this->all($db, 'SELECT staff_id, service_id FROM booking_staff_services WHERE company_id = :c ORDER BY staff_id, service_id', $companyId);
            $hours = $this->all($db, "SELECT staff_id, location_id, iso_weekday, to_char(opens_at, 'HH24:MI') AS opens, to_char(closes_at, 'HH24:MI') AS closes
                FROM booking_weekly_hours WHERE company_id = :c ORDER BY staff_id, iso_weekday, opens_at", $companyId);
            $int = static fn (array $row, array $keys): array => array_merge($row, array_combine($keys, array_map(static fn ($k) => (int) $row[$k], $keys)));
            $staffOut = [];
            foreach ($staff as $s) {
                $id = (int) $s['id'];
                $staffOut[] = [
                    'id' => $id, 'display_name' => $s['display_name'], 'central_user_id' => $s['central_user_id'],
                    'service_ids' => array_values(array_map(static fn ($l) => (int) $l['service_id'], array_filter($links, static fn ($l) => (int) $l['staff_id'] === $id))),
                    'weekly_hours' => array_values(array_map(static fn ($h) => ['location_id' => (int) $h['location_id'], 'iso_weekday' => (int) $h['iso_weekday'], 'opens' => $h['opens'], 'closes' => $h['closes']],
                        array_filter($hours, static fn ($h) => (int) $h['staff_id'] === $id))),
                ];
            }
            return [
                'contract_version' => NativeBookingEngine::CONTRACT_VERSION,
                'locations' => array_map(static fn ($l) => $int($l, ['id']), $locations),
                'services' => array_map(static fn ($s) => $int($s, ['id', 'location_id', 'duration_minutes', 'slot_interval_minutes', 'buffer_before_minutes', 'buffer_after_minutes', 'min_notice_minutes', 'capacity', 'price_cents', 'version']), $services),
                'staff' => $staffOut,
            ];
        });
    }

    public function createLocation(string $companyId, array $in): array
    {
        $name = $this->name($in['name'] ?? null, 'name');
        $tz = $in['timezone'] ?? null;
        if (!is_string($tz)) {
            throw new BookingError('invalid_request', 'timezone is required, for example Australia/Melbourne');
        }
        SlotPlanner::zone($tz);
        return $this->run($companyId, fn (\PDO $db): array => ['id' => $this->insertId($db,
            'INSERT INTO booking_locations (company_id, name, timezone, created_at, updated_at) VALUES (:c, :n, :tz, now(), now())',
            ['c' => $companyId, 'n' => $name, 'tz' => $tz]), 'name' => $name, 'timezone' => $tz]);
    }

    public function createService(string $companyId, array $in): array
    {
        $v = [
            'location_id' => $this->int($in, 'location_id', null, 1, PHP_INT_MAX),
            'name' => $this->name($in['name'] ?? null, 'name'),
            'duration_minutes' => $this->int($in, 'duration_minutes', null, 5, 1440),
            'slot_interval_minutes' => $this->int($in, 'slot_interval_minutes', 30, 5, 1440),
            'buffer_before_minutes' => $this->int($in, 'buffer_before_minutes', 0, 0, 240),
            'buffer_after_minutes' => $this->int($in, 'buffer_after_minutes', 0, 0, 240),
            'min_notice_minutes' => $this->int($in, 'min_notice_minutes', 0, 0, 43200),
            'capacity' => $this->int($in, 'capacity', 1, 1, 100),
            'price_cents' => $this->int($in, 'price_cents', 0, 0, 100000000),
        ];
        $currency = $in['currency'] ?? 'AUD';
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new BookingError('invalid_request', 'currency must be a three-letter code such as AUD');
        }
        $v['currency'] = $currency;
        return $this->run($companyId, function (\PDO $db) use ($companyId, $v): array {
            $this->assertExists($db, 'booking_locations', $companyId, $v['location_id'], 'Location');
            $id = $this->insertId($db, 'INSERT INTO booking_services (company_id, location_id, name, duration_minutes, slot_interval_minutes,
                buffer_before_minutes, buffer_after_minutes, min_notice_minutes, capacity, price_cents, currency, created_at, updated_at)
                VALUES (:c, :location_id, :name, :duration_minutes, :slot_interval_minutes, :buffer_before_minutes, :buffer_after_minutes,
                :min_notice_minutes, :capacity, :price_cents, :currency, now(), now())', ['c' => $companyId] + $v);
            return ['id' => $id] + $v;
        });
    }

    public function createStaff(string $companyId, array $in): array
    {
        $name = $this->name($in['display_name'] ?? null, 'display_name');
        $central = $in['central_user_id'] ?? null;
        if ($central !== null && (!is_string($central) || !preg_match('/^[A-Za-z0-9._:@-]{1,191}$/D', $central))) {
            throw new BookingError('invalid_request', 'central_user_id is not a valid id');
        }
        return $this->run($companyId, fn (\PDO $db): array => ['id' => $this->insertId($db,
            'INSERT INTO booking_staff (company_id, display_name, central_user_id, created_at, updated_at) VALUES (:c, :n, :u, now(), now())',
            ['c' => $companyId, 'n' => $name, 'u' => $central]), 'display_name' => $name, 'central_user_id' => $central]);
    }

    /** Replace the services a staff member offers. */
    public function setStaffServices(string $companyId, int $staffId, mixed $serviceIds): array
    {
        if (!is_array($serviceIds) || count($serviceIds) > 200) {
            throw new BookingError('invalid_request', 'service_ids must be a list');
        }
        $ids = [];
        foreach ($serviceIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw new BookingError('invalid_request', 'service_ids must be positive integers');
            }
            $ids[$id] = $id;
        }
        return $this->run($companyId, function (\PDO $db) use ($companyId, $staffId, $ids): array {
            $this->assertExists($db, 'booking_staff', $companyId, $staffId, 'Staff member');
            foreach ($ids as $id) {
                $this->assertExists($db, 'booking_services', $companyId, $id, 'Service');
            }
            $db->prepare('DELETE FROM booking_staff_services WHERE company_id = :c AND staff_id = :s')->execute(['c' => $companyId, 's' => $staffId]);
            $ins = $db->prepare('INSERT INTO booking_staff_services (company_id, staff_id, service_id) VALUES (:c, :s, :v)');
            foreach ($ids as $id) {
                $ins->execute(['c' => $companyId, 's' => $staffId, 'v' => $id]);
            }
            return ['staff_id' => $staffId, 'service_ids' => array_values($ids)];
        });
    }

    /** Replace a staff member's weekly hours at one location. */
    public function setWeeklyHours(string $companyId, int $staffId, array $in): array
    {
        $locationId = $this->int($in, 'location_id', null, 1, PHP_INT_MAX);
        $hours = $in['hours'] ?? null;
        if (!is_array($hours) || count($hours) > 70) {
            throw new BookingError('invalid_request', 'hours must be a list of {iso_weekday, opens, closes}');
        }
        $rows = [];
        foreach ($hours as $h) {
            if (!is_array($h)) {
                throw new BookingError('invalid_request', 'hours must be a list of {iso_weekday, opens, closes}');
            }
            $day = $this->int($h, 'iso_weekday', null, 1, 7);
            $opens = $h['opens'] ?? null;
            $closes = $h['closes'] ?? null;
            if (!is_string($opens) || !is_string($closes) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $opens)
                || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $closes) || $closes <= $opens) {
                throw new BookingError('invalid_request', 'opens and closes must be HH:MM, with closes after opens');
            }
            foreach ($rows as $r) {
                if ($r[0] === $day && $opens < $r[2] && $closes > $r[1]) {
                    throw new BookingError('invalid_request', 'hours on the same day must not overlap');
                }
            }
            $rows[] = [$day, $opens, $closes];
        }
        return $this->run($companyId, function (\PDO $db) use ($companyId, $staffId, $locationId, $rows): array {
            $this->assertExists($db, 'booking_staff', $companyId, $staffId, 'Staff member');
            $this->assertExists($db, 'booking_locations', $companyId, $locationId, 'Location');
            $db->prepare('DELETE FROM booking_weekly_hours WHERE company_id = :c AND staff_id = :s AND location_id = :l')
                ->execute(['c' => $companyId, 's' => $staffId, 'l' => $locationId]);
            $ins = $db->prepare('INSERT INTO booking_weekly_hours (company_id, staff_id, location_id, iso_weekday, opens_at, closes_at) VALUES (:c, :s, :l, :d, :o, :e)');
            foreach ($rows as [$d, $o, $e]) {
                $ins->execute(['c' => $companyId, 's' => $staffId, 'l' => $locationId, 'd' => $d, 'o' => $o, 'e' => $e]);
            }
            return ['staff_id' => $staffId, 'location_id' => $locationId,
                'hours' => array_map(static fn ($r) => ['iso_weekday' => $r[0], 'opens' => $r[1], 'closes' => $r[2]], $rows)];
        });
    }

    public function addTimeOff(string $companyId, int $staffId, array $in): array
    {
        $from = SlotPlanner::parseInstant($in['starts_at'] ?? null);
        $until = SlotPlanner::parseInstant($in['ends_at'] ?? null);
        if ($until <= $from || $until - $from > 366 * 86400) {
            throw new BookingError('invalid_request', 'ends_at must be after starts_at, within a year');
        }
        $reason = $in['reason'] ?? null;
        if ($reason !== null) {
            $reason = $this->name($reason, 'reason');
        }
        return $this->run($companyId, function (\PDO $db) use ($companyId, $staffId, $from, $until, $reason): array {
            $this->assertExists($db, 'booking_staff', $companyId, $staffId, 'Staff member');
            $id = $this->insertId($db, 'INSERT INTO booking_time_off (company_id, staff_id, starts_at, ends_at, reason) VALUES (:c, :s, :f, :u, :r)',
                ['c' => $companyId, 's' => $staffId, 'f' => gmdate('Y-m-d H:i:s', $from).'+00', 'u' => gmdate('Y-m-d H:i:s', $until).'+00', 'r' => $reason]);
            return ['id' => $id, 'staff_id' => $staffId, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', $from), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', $until), 'reason' => $reason];
        });
    }

    /** Archive a service or staff member. Existing bookings stay; no new slots are offered. */
    public function archive(string $companyId, string $kind, int $id): array
    {
        $table = ['service' => 'booking_services', 'staff' => 'booking_staff'][$kind] ?? null;
        if ($table === null) {
            throw new BookingError('invalid_request');
        }
        return $this->run($companyId, function (\PDO $db) use ($companyId, $table, $id, $kind): array {
            $st = $db->prepare("UPDATE {$table} SET archived_at = now(), updated_at = now() WHERE company_id = :c AND id = :id AND archived_at IS NULL");
            $st->execute(['c' => $companyId, 'id' => $id]);
            if ($st->rowCount() !== 1) {
                throw new BookingError('not_found');
            }
            return [$kind.'_id' => $id, 'archived' => true];
        });
    }

    // ---- internals -------------------------------------------------------

    private function run(string $companyId, callable $work): array
    {
        try {
            CanonicalCompanyTransaction::assertCompanyId($companyId);
        } catch (\InvalidArgumentException $e) {
            throw new BookingError('invalid_request', 'company_id must be a Central company UUID');
        }
        return CanonicalCompanyTransaction::run($this->pdo, $companyId, $work);
    }

    private function assertExists(\PDO $db, string $table, string $companyId, int $id, string $label): void
    {
        $st = $db->prepare("SELECT 1 FROM {$table} WHERE company_id = :c AND id = :id AND archived_at IS NULL");
        $st->execute(['c' => $companyId, 'id' => $id]);
        if ($st->fetchColumn() === false) {
            throw new BookingError('not_found', $label.' not found');
        }
    }

    private function insertId(\PDO $db, string $sql, array $params): int
    {
        $st = $db->prepare($sql.' RETURNING id');
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    private function all(\PDO $db, string $sql, string $companyId): array
    {
        $st = $db->prepare($sql);
        $st->execute(['c' => $companyId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function name(mixed $value, string $field): string
    {
        $v = is_string($value) ? trim($value) : '';
        if ($v === '' || mb_strlen($v) > 160 || preg_match('/[\x00-\x1F\x7F]/u', $v)) {
            throw new BookingError('invalid_request', $field.' is required (up to 160 characters)');
        }
        return $v;
    }

    private function int(array $in, string $key, ?int $default, int $min, int $max): int
    {
        $v = $in[$key] ?? $default;
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new BookingError('invalid_request', "$key must be a whole number from $min to $max");
        }
        return $v;
    }
}
