<?php
declare(strict_types=1);

namespace App\Booking\Native;

use App\Booking\Database\CanonicalCompanyTransaction;

/**
 * The one booking authority for a Central company, on PostgreSQL (Scheduled #58).
 *
 * Every call runs inside CanonicalCompanyTransaction, so row level security
 * limits it to the caller's company, and every query also names company_id.
 * Writes for one staff member are serialised with a transaction-scoped
 * advisory lock, and the slot is re-checked after the lock is taken, so two
 * customers racing for the last place get one booking and one refusal.
 * Writes are idempotent per (company, idempotency key).
 */
final class NativeBookingEngine
{
    public const CONTRACT_VERSION = 1;
    private const HOLD_SECONDS_DEFAULT = 600;
    private const HOLD_SECONDS_MAX = 1800;

    /** @var \Closure():int */
    private \Closure $clock;

    public function __construct(private \PDO $pdo, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Free slots for one service on one local date, per eligible staff member. */
    public function availability(string $companyId, int $serviceId, string $date, ?int $staffId = null): array
    {
        SlotPlanner::assertDate($date);
        return $this->run($companyId, function (\PDO $db) use ($companyId, $serviceId, $date, $staffId): array {
            $service = $this->service($db, $companyId, $serviceId);
            $tz = $service['timezone'];
            $weekday = SlotPlanner::isoWeekday($date, $tz);
            $earliest = $this->now() + (int) $service['min_notice_minutes'] * 60;
            $slots = [];
            foreach ($this->eligibleStaff($db, $companyId, $serviceId, $staffId) as $staff) {
                $hours = $this->hours($db, $companyId, $staff, (int) $service['location_id'], $weekday);
                if ($hours === []) {
                    continue;
                }
                [$from, $until] = $this->dayBounds($date, $tz);
                $busy = $this->busy($db, $companyId, $staff, $from, $until, null);
                foreach (SlotPlanner::slots($date, $tz, $hours, $service, $busy, $earliest) as $start) {
                    $slots[] = [
                        'staff_id' => $staff,
                        'starts_at' => SlotPlanner::format($start, $tz),
                        'ends_at' => SlotPlanner::format($start + (int) $service['duration_minutes'] * 60, $tz),
                    ];
                }
            }
            usort($slots, static fn (array $a, array $b): int => [$a['starts_at'], $a['staff_id']] <=> [$b['starts_at'], $b['staff_id']]);
            return [
                'contract_version' => self::CONTRACT_VERSION,
                'service_id' => $serviceId,
                'date' => $date,
                'timezone' => $tz,
                'slots' => $slots,
            ];
        });
    }

    /** Hold a slot for a short time while the customer checks out. */
    public function hold(string $companyId, array $input): array
    {
        $serviceId = $this->positiveInt($input['service_id'] ?? null, 'service_id');
        $staffId = $this->positiveInt($input['staff_id'] ?? null, 'staff_id');
        $start = SlotPlanner::parseInstant($input['starts_at'] ?? null);
        $key = $this->idempotencyKey($input['idempotency_key'] ?? null);
        $ttl = $input['ttl_seconds'] ?? self::HOLD_SECONDS_DEFAULT;
        if (!is_int($ttl) || $ttl < 60 || $ttl > self::HOLD_SECONDS_MAX) {
            throw new BookingError('invalid_request', 'ttl_seconds must be between 60 and 1800');
        }
        $hash = hash('sha256', json_encode(['hold', $serviceId, $staffId, $start, $ttl], JSON_THROW_ON_ERROR));

        return $this->run($companyId, function (\PDO $db) use ($companyId, $serviceId, $staffId, $start, $key, $ttl, $hash): array {
            if (($replay = $this->existingHold($db, $companyId, $key, $hash)) !== null) {
                return $replay;
            }
            $this->lockStaff($db, $companyId, $staffId);
            if (($replay = $this->existingHold($db, $companyId, $key, $hash)) !== null) {
                return $replay;
            }
            $service = $this->service($db, $companyId, $serviceId);
            [$blockedFrom, $blockedUntil, $end] = $this->assertBookable($db, $companyId, $service, $staffId, $start, null);
            $id = self::uuid();
            $now = $this->now();
            $this->insert($db, 'booking_holds', [
                'id' => $id, 'company_id' => $companyId, 'service_id' => $serviceId, 'staff_id' => $staffId,
                'starts_at' => self::ts($start), 'ends_at' => self::ts($end),
                'blocked_from' => self::ts($blockedFrom), 'blocked_until' => self::ts($blockedUntil),
                'expires_at' => self::ts($now + $ttl), 'idempotency_key' => $key, 'request_hash' => $hash,
                'created_at' => self::ts($now),
            ]);
            return $this->holdView($db, $companyId, $id, false);
        });
    }

    /** Commit a booking, optionally converting a hold the same customer took. */
    public function commit(string $companyId, array $input): array
    {
        $serviceId = $this->positiveInt($input['service_id'] ?? null, 'service_id');
        $staffId = $this->positiveInt($input['staff_id'] ?? null, 'staff_id');
        $start = SlotPlanner::parseInstant($input['starts_at'] ?? null);
        $key = $this->idempotencyKey($input['idempotency_key'] ?? null);
        $customer = $this->customer($input['customer'] ?? null);
        $holdId = $input['hold_id'] ?? null;
        if ($holdId !== null && (!is_string($holdId) || !self::isUuid($holdId))) {
            throw new BookingError('invalid_request', 'hold_id must be a UUID');
        }
        $hash = hash('sha256', json_encode(
            ['commit', $serviceId, $staffId, $start, $customer, $holdId],
            JSON_THROW_ON_ERROR
        ));

        try {
            return $this->run($companyId, function (\PDO $db) use ($companyId, $serviceId, $staffId, $start, $key, $customer, $holdId, $hash): array {
                if (($replay = $this->existingBooking($db, $companyId, $key, $hash)) !== null) {
                    return $replay;
                }
                $this->lockStaff($db, $companyId, $staffId);
                if (($replay = $this->existingBooking($db, $companyId, $key, $hash)) !== null) {
                    return $replay;
                }
                $service = $this->service($db, $companyId, $serviceId);
                if ($holdId !== null) {
                    $this->assertHold($db, $companyId, $holdId, $serviceId, $staffId, $start);
                }
                [$blockedFrom, $blockedUntil, $end] = $this->assertBookable($db, $companyId, $service, $staffId, $start, $holdId);
                $id = self::uuid();
                $now = self::ts($this->now());
                $this->insert($db, 'booking_bookings', [
                    'id' => $id, 'company_id' => $companyId, 'service_id' => $serviceId, 'staff_id' => $staffId,
                    'location_id' => (int) $service['location_id'], 'hold_id' => $holdId,
                    'starts_at' => self::ts($start), 'ends_at' => self::ts($end),
                    'blocked_from' => self::ts($blockedFrom), 'blocked_until' => self::ts($blockedUntil),
                    'status' => 'confirmed', 'customer_name' => $customer['name'],
                    'customer_email' => $customer['email'], 'customer_phone' => $customer['phone'],
                    'price_cents' => (int) $service['price_cents'], 'currency' => $service['currency'],
                    'idempotency_key' => $key, 'request_hash' => $hash, 'version' => 1,
                    'contract_version' => self::CONTRACT_VERSION, 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($holdId !== null) {
                    $release = $db->prepare('UPDATE booking_holds SET released_at = :now WHERE company_id = :c AND id = :id');
                    $release->execute(['now' => $now, 'c' => $companyId, 'id' => $holdId]);
                }
                return $this->bookingView($db, $companyId, $id, false);
            });
        } catch (\PDOException $e) {
            // Same key used concurrently for a different staff member: the unique index decides.
            if ($e->getCode() === '23505') {
                throw new BookingError('idempotency_conflict', 'That idempotency key was already used');
            }
            throw $e;
        }
    }

    /** Cancel with optimistic concurrency: the caller names the version it last saw. */
    public function cancel(string $companyId, string $bookingId, int $expectedVersion): array
    {
        if (!self::isUuid($bookingId)) {
            throw new BookingError('not_found');
        }
        return $this->run($companyId, function (\PDO $db) use ($companyId, $bookingId, $expectedVersion): array {
            $now = self::ts($this->now());
            $update = $db->prepare("UPDATE booking_bookings SET status = 'cancelled', cancelled_at = :now, updated_at = :now, version = version + 1
                WHERE company_id = :c AND id = :id AND version = :v AND status = 'confirmed'");
            $update->execute(['now' => $now, 'c' => $companyId, 'id' => $bookingId, 'v' => $expectedVersion]);
            if ($update->rowCount() === 1) {
                return $this->bookingView($db, $companyId, $bookingId, false);
            }
            $row = $this->row($db, 'SELECT status, version FROM booking_bookings WHERE company_id = :c AND id = :id', ['c' => $companyId, 'id' => $bookingId]);
            if ($row === null) {
                throw new BookingError('not_found');
            }
            if ($row['status'] === 'cancelled') {
                throw new BookingError('already_cancelled');
            }
            throw new BookingError('version_conflict', 'The booking changed since version '.$expectedVersion);
        });
    }

    /** Bookings that start between two local dates (inclusive), at most 31 days, oldest first. */
    public function listBookings(string $companyId, string $fromDate, string $toDate, ?string $status = null): array
    {
        SlotPlanner::assertDate($fromDate);
        SlotPlanner::assertDate($toDate);
        if ($toDate < $fromDate || (strtotime($toDate) - strtotime($fromDate)) > 30 * 86400) {
            throw new BookingError('invalid_request', 'to must be on or after from, within 31 days');
        }
        if ($status !== null && !in_array($status, ['confirmed', 'cancelled'], true)) {
            throw new BookingError('invalid_request', 'status must be confirmed or cancelled');
        }
        return $this->run($companyId, function (\PDO $db) use ($companyId, $fromDate, $toDate, $status): array {
            // Widen by a day each side, then keep the rows whose local date falls in range.
            $sql = 'SELECT b.id, l.timezone, EXTRACT(EPOCH FROM b.starts_at)::bigint AS starts FROM booking_bookings b
                JOIN booking_locations l ON l.company_id = b.company_id AND l.id = b.location_id
                WHERE b.company_id = :c AND b.starts_at >= :f AND b.starts_at < :u';
            $params = ['c' => $companyId, 'f' => gmdate('Y-m-d', strtotime($fromDate.' UTC') - 86400).' 00:00:00+00',
                'u' => gmdate('Y-m-d', strtotime($toDate.' UTC') + 2 * 86400).' 00:00:00+00'];
            if ($status !== null) {
                $sql .= ' AND b.status = :st';
                $params['st'] = $status;
            }
            $st = $db->prepare($sql.' ORDER BY b.starts_at, b.id LIMIT 2001');
            $st->execute($params);
            $out = [];
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $local = SlotPlanner::localDate((int) $r['starts'], $r['timezone']);
                if ($local >= $fromDate && $local <= $toDate) {
                    $out[] = $this->bookingView($db, $companyId, $r['id'], false);
                }
            }
            if (count($out) > 2000) {
                throw new BookingError('invalid_request', 'Too many bookings in that range; ask for fewer days');
            }
            return ['contract_version' => self::CONTRACT_VERSION, 'from' => $fromDate, 'to' => $toDate, 'bookings' => $out];
        });
    }

    public function get(string $companyId, string $bookingId): array
    {
        if (!self::isUuid($bookingId)) {
            throw new BookingError('not_found');
        }
        return $this->run($companyId, fn (\PDO $db): array => $this->bookingView($db, $companyId, $bookingId, false));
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

    /** @return array{0:int,1:int,2:int} blocked_from, blocked_until, end */
    private function assertBookable(\PDO $db, string $companyId, array $service, int $staffId, int $start, ?string $ignoreHold): array
    {
        $serviceId = (int) $service['id'];
        if (!in_array($staffId, $this->eligibleStaff($db, $companyId, $serviceId, $staffId), true)) {
            throw new BookingError('not_found', 'That staff member does not offer this service');
        }
        $tz = $service['timezone'];
        $date = SlotPlanner::localDate($start, $tz);
        $hours = $this->hours($db, $companyId, $staffId, (int) $service['location_id'], SlotPlanner::isoWeekday($date, $tz));
        [$from, $until] = $this->dayBounds($date, $tz);
        $busy = $this->busy($db, $companyId, $staffId, $from, $until, $ignoreHold);
        $earliest = $this->now() + (int) $service['min_notice_minutes'] * 60;
        if (!in_array($start, SlotPlanner::slots($date, $tz, $hours, $service, $busy, $earliest), true)) {
            throw new BookingError('slot_unavailable', 'That time is no longer available');
        }
        $end = $start + (int) $service['duration_minutes'] * 60;
        return [$start - (int) $service['buffer_before_minutes'] * 60, $end + (int) $service['buffer_after_minutes'] * 60, $end];
    }

    private function assertHold(\PDO $db, string $companyId, string $holdId, int $serviceId, int $staffId, int $start): void
    {
        $hold = $this->row($db, 'SELECT service_id, staff_id, EXTRACT(EPOCH FROM starts_at)::bigint AS starts,
            EXTRACT(EPOCH FROM expires_at)::bigint AS expires, released_at FROM booking_holds
            WHERE company_id = :c AND id = :id FOR UPDATE', ['c' => $companyId, 'id' => $holdId]);
        if ($hold === null || $hold['released_at'] !== null || (int) $hold['expires'] <= $this->now()
            || (int) $hold['service_id'] !== $serviceId || (int) $hold['staff_id'] !== $staffId
            || (int) $hold['starts'] !== $start) {
            throw new BookingError('hold_invalid', 'The hold has expired or does not match this booking');
        }
    }

    private function service(\PDO $db, string $companyId, int $serviceId): array
    {
        $row = $this->row($db, 'SELECT s.id, s.location_id, s.duration_minutes, s.slot_interval_minutes, s.buffer_before_minutes,
            s.buffer_after_minutes, s.min_notice_minutes, s.capacity, s.price_cents, s.currency, l.timezone
            FROM booking_services s JOIN booking_locations l ON l.company_id = s.company_id AND l.id = s.location_id
            WHERE s.company_id = :c AND s.id = :id AND s.archived_at IS NULL AND l.archived_at IS NULL',
            ['c' => $companyId, 'id' => $serviceId]);
        if ($row === null) {
            throw new BookingError('not_found', 'Service not found');
        }
        return $row;
    }

    /** @return list<int> */
    private function eligibleStaff(\PDO $db, string $companyId, int $serviceId, ?int $staffId): array
    {
        $sql = 'SELECT st.id FROM booking_staff_services ss JOIN booking_staff st ON st.company_id = ss.company_id AND st.id = ss.staff_id
            WHERE ss.company_id = :c AND ss.service_id = :s AND st.archived_at IS NULL';
        $params = ['c' => $companyId, 's' => $serviceId];
        if ($staffId !== null) {
            $sql .= ' AND st.id = :st';
            $params['st'] = $staffId;
        }
        $stmt = $db->prepare($sql.' ORDER BY st.id');
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function hours(\PDO $db, string $companyId, int $staffId, int $locationId, int $weekday): array
    {
        $stmt = $db->prepare("SELECT to_char(opens_at, 'HH24:MI:SS') AS opens, to_char(closes_at, 'HH24:MI:SS') AS closes
            FROM booking_weekly_hours WHERE company_id = :c AND staff_id = :st AND location_id = :l AND iso_weekday = :w ORDER BY opens_at");
        $stmt->execute(['c' => $companyId, 'st' => $staffId, 'l' => $locationId, 'w' => $weekday]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Blocked windows for one staff member: confirmed bookings, live holds and time off. */
    private function busy(\PDO $db, string $companyId, int $staffId, int $from, int $until, ?string $ignoreHold): array
    {
        $stmt = $db->prepare("
            SELECT EXTRACT(EPOCH FROM blocked_from)::bigint AS f, EXTRACT(EPOCH FROM blocked_until)::bigint AS u, service_id
              FROM booking_bookings WHERE company_id = :c1 AND staff_id = :s1 AND status = 'confirmed'
               AND blocked_from < :u1 AND blocked_until > :f1
            UNION ALL
            SELECT EXTRACT(EPOCH FROM blocked_from)::bigint, EXTRACT(EPOCH FROM blocked_until)::bigint, service_id
              FROM booking_holds WHERE company_id = :c2 AND staff_id = :s2 AND released_at IS NULL AND expires_at > :now
               AND blocked_from < :u2 AND blocked_until > :f2 AND id IS DISTINCT FROM CAST(:ignore AS uuid)
            UNION ALL
            SELECT EXTRACT(EPOCH FROM starts_at)::bigint, EXTRACT(EPOCH FROM ends_at)::bigint, NULL
              FROM booking_time_off WHERE company_id = :c3 AND staff_id = :s3 AND starts_at < :u3 AND ends_at > :f3");
        $f = self::ts($from);
        $u = self::ts($until);
        $stmt->execute([
            'c1' => $companyId, 's1' => $staffId, 'u1' => $u, 'f1' => $f,
            'c2' => $companyId, 's2' => $staffId, 'u2' => $u, 'f2' => $f, 'now' => self::ts($this->now()), 'ignore' => $ignoreHold,
            'c3' => $companyId, 's3' => $staffId, 'u3' => $u, 'f3' => $f,
        ]);
        return array_map(static fn (array $r): array => [
            'from' => (int) $r['f'], 'until' => (int) $r['u'],
            'service_id' => $r['service_id'] === null ? null : (int) $r['service_id'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** A local day widened by a day each side, so buffers across midnight are seen. */
    private function dayBounds(string $date, string $tz): array
    {
        $start = (new \DateTimeImmutable($date.' 00:00:00', SlotPlanner::zone($tz)))->getTimestamp();
        return [$start - 86400, $start + 2 * 86400];
    }

    private function lockStaff(\PDO $db, string $companyId, int $staffId): void
    {
        $lock = $db->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))');
        $lock->execute(['k' => 'scheduled.booking:'.$companyId.':staff:'.$staffId]);
    }

    private function existingBooking(\PDO $db, string $companyId, string $key, string $hash): ?array
    {
        $row = $this->row($db, 'SELECT id, request_hash FROM booking_bookings WHERE company_id = :c AND idempotency_key = :k', ['c' => $companyId, 'k' => $key]);
        if ($row === null) {
            return null;
        }
        if (!hash_equals($row['request_hash'], $hash)) {
            throw new BookingError('idempotency_conflict', 'That idempotency key was already used for a different booking');
        }
        return $this->bookingView($db, $companyId, $row['id'], true);
    }

    private function existingHold(\PDO $db, string $companyId, string $key, string $hash): ?array
    {
        $row = $this->row($db, 'SELECT id, request_hash FROM booking_holds WHERE company_id = :c AND idempotency_key = :k', ['c' => $companyId, 'k' => $key]);
        if ($row === null) {
            return null;
        }
        if (!hash_equals($row['request_hash'], $hash)) {
            throw new BookingError('idempotency_conflict', 'That idempotency key was already used for a different hold');
        }
        return $this->holdView($db, $companyId, $row['id'], true);
    }

    private function bookingView(\PDO $db, string $companyId, string $id, bool $replayed): array
    {
        $row = $this->row($db, "SELECT b.id, b.status, b.service_id, b.staff_id, b.location_id, b.hold_id,
            EXTRACT(EPOCH FROM b.starts_at)::bigint AS starts, EXTRACT(EPOCH FROM b.ends_at)::bigint AS ends,
            b.customer_name, b.customer_email, b.customer_phone, b.price_cents, b.currency, b.version, b.contract_version, l.timezone
            FROM booking_bookings b JOIN booking_locations l ON l.company_id = b.company_id AND l.id = b.location_id
            WHERE b.company_id = :c AND b.id = :id", ['c' => $companyId, 'id' => $id]);
        if ($row === null) {
            throw new BookingError('not_found');
        }
        return [
            'id' => $row['id'], 'status' => $row['status'], 'service_id' => (int) $row['service_id'],
            'staff_id' => (int) $row['staff_id'], 'location_id' => (int) $row['location_id'], 'hold_id' => $row['hold_id'],
            'starts_at' => SlotPlanner::format((int) $row['starts'], $row['timezone']),
            'ends_at' => SlotPlanner::format((int) $row['ends'], $row['timezone']),
            'timezone' => $row['timezone'],
            'customer' => ['name' => $row['customer_name'], 'email' => $row['customer_email'], 'phone' => $row['customer_phone']],
            'price_cents' => (int) $row['price_cents'], 'currency' => $row['currency'],
            'version' => (int) $row['version'], 'contract_version' => (int) $row['contract_version'], 'replayed' => $replayed,
        ];
    }

    private function holdView(\PDO $db, string $companyId, string $id, bool $replayed): array
    {
        $row = $this->row($db, 'SELECT h.id, h.service_id, h.staff_id, EXTRACT(EPOCH FROM h.starts_at)::bigint AS starts,
            EXTRACT(EPOCH FROM h.ends_at)::bigint AS ends, EXTRACT(EPOCH FROM h.expires_at)::bigint AS expires, h.released_at, l.timezone
            FROM booking_holds h JOIN booking_services s ON s.company_id = h.company_id AND s.id = h.service_id
            JOIN booking_locations l ON l.company_id = s.company_id AND l.id = s.location_id
            WHERE h.company_id = :c AND h.id = :id', ['c' => $companyId, 'id' => $id]);
        if ($row === null) {
            throw new BookingError('not_found');
        }
        return [
            'id' => $row['id'], 'service_id' => (int) $row['service_id'], 'staff_id' => (int) $row['staff_id'],
            'starts_at' => SlotPlanner::format((int) $row['starts'], $row['timezone']),
            'ends_at' => SlotPlanner::format((int) $row['ends'], $row['timezone']),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['expires']),
            'released' => $row['released_at'] !== null, 'contract_version' => self::CONTRACT_VERSION, 'replayed' => $replayed,
        ];
    }

    private function customer(mixed $c): array
    {
        if (!is_array($c)) {
            throw new BookingError('invalid_request', 'customer is required');
        }
        $name = is_string($c['name'] ?? null) ? trim($c['name']) : '';
        $email = is_string($c['email'] ?? null) ? strtolower(trim($c['email'])) : '';
        $phone = $c['phone'] ?? null;
        if ($name === '' || mb_strlen($name) > 160 || preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            throw new BookingError('invalid_request', 'customer.name is required (up to 160 characters)');
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new BookingError('invalid_request', 'customer.email must be an email address');
        }
        if ($phone !== null && (!is_string($phone) || !preg_match('/^[0-9+() .-]{3,40}$/D', $phone))) {
            throw new BookingError('invalid_request', 'customer.phone is not a phone number');
        }
        return ['name' => $name, 'email' => $email, 'phone' => $phone === null ? null : trim($phone)];
    }

    private function idempotencyKey(mixed $key): string
    {
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9._:-]{8,100}$/D', $key)) {
            throw new BookingError('invalid_request', 'idempotency_key must be 8 to 100 letters, digits or ._:-');
        }
        return $key;
    }

    private function positiveInt(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1) {
            throw new BookingError('invalid_request', $field.' must be a positive integer');
        }
        return $value;
    }

    private function insert(\PDO $db, string $table, array $values): void
    {
        $columns = array_keys($values);
        $stmt = $db->prepare('INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES (:'.implode(', :', $columns).')');
        $stmt->execute($values);
    }

    private function row(\PDO $db, string $sql, array $params): ?array
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private static function ts(int $instant): string
    {
        return gmdate('Y-m-d H:i:s', $instant).'+00';
    }

    public static function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value);
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
