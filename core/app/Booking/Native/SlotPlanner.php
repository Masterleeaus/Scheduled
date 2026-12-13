<?php
declare(strict_types=1);

namespace App\Booking\Native;

/**
 * Pure slot arithmetic. Opening hours are local wall-clock times in the
 * location's time zone; every other value is an absolute instant (Unix
 * seconds), so daylight-saving changes are handled by the time zone database:
 * a skipped local hour has no slots and a repeated local hour has two sets.
 */
final class SlotPlanner
{
    /**
     * @param list<array{opens:string,closes:string}> $hours
     * @param list<array{from:int,until:int,service_id:?int}> $busy blocked windows; service_id null = time off
     * @return list<int> slot start instants, ascending
     */
    public static function slots(
        string $date,
        string $timezone,
        array $hours,
        array $service,
        array $busy,
        int $earliestStart
    ): array {
        $zone = self::zone($timezone);
        self::assertDate($date);
        $duration = (int) $service['duration_minutes'] * 60;
        $interval = (int) $service['slot_interval_minutes'] * 60;
        $before = (int) $service['buffer_before_minutes'] * 60;
        $after = (int) $service['buffer_after_minutes'] * 60;
        $capacity = max(1, (int) $service['capacity']);
        $serviceId = (int) $service['id'];
        if ($duration <= 0 || $interval <= 0) {
            throw new BookingError('invalid_request', 'Service duration and interval must be positive');
        }

        $starts = [];
        foreach ($hours as $window) {
            $open = self::instant($date, (string) $window['opens'], $zone);
            $close = self::instant($date, (string) $window['closes'], $zone);
            for ($t = $open; $t + $duration <= $close; $t += $interval) {
                if ($t < $earliestStart) {
                    continue;
                }
                if (self::fits($t - $before, $t + $duration + $after, $serviceId, $capacity, $busy)) {
                    $starts[$t] = $t;
                }
            }
        }
        ksort($starts);
        return array_values($starts);
    }

    /** @param list<array{from:int,until:int,service_id:?int}> $busy */
    public static function fits(int $from, int $until, int $serviceId, int $capacity, array $busy): bool
    {
        $same = 0;
        foreach ($busy as $b) {
            if ((int) $b['from'] < $until && (int) $b['until'] > $from) {
                if ($b['service_id'] === null || (int) $b['service_id'] !== $serviceId) {
                    return false;
                }
                $same++;
            }
        }
        return $same < $capacity;
    }

    public static function localDate(int $instant, string $timezone): string
    {
        return (new \DateTimeImmutable('@'.$instant))->setTimezone(self::zone($timezone))->format('Y-m-d');
    }

    /** ISO weekday (1 = Monday) of a local calendar date. */
    public static function isoWeekday(string $date, string $timezone): int
    {
        self::assertDate($date);
        return (int) (new \DateTimeImmutable($date.' 12:00:00', self::zone($timezone)))->format('N');
    }

    public static function format(int $instant, string $timezone): string
    {
        return (new \DateTimeImmutable('@'.$instant))->setTimezone(self::zone($timezone))->format('Y-m-d\TH:i:sP');
    }

    /** Parse an ISO 8601 instant that carries an explicit offset or Z. */
    public static function parseInstant(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            throw new BookingError('invalid_request', 'starts_at must be an ISO 8601 time with an offset');
        }
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception $e) {
            throw new BookingError('invalid_request', 'starts_at is not a valid time');
        }
    }

    public static function zone(string $timezone): \DateTimeZone
    {
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new BookingError('invalid_request', 'Unknown time zone');
        }
        return new \DateTimeZone($timezone);
    }

    public static function assertDate(mixed $date): void
    {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            throw new BookingError('invalid_request', 'date must be YYYY-MM-DD');
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        if (!checkdate($m, $d, $y)) {
            throw new BookingError('invalid_request', 'date is not a calendar date');
        }
    }

    private static function instant(string $date, string $time, \DateTimeZone $zone): int
    {
        if (!preg_match('/^\d{2}:\d{2}(?::\d{2})?$/D', $time)) {
            throw new BookingError('invalid_request', 'Opening hours must be HH:MM');
        }
        return (new \DateTimeImmutable($date.' '.$time, $zone))->getTimestamp();
    }
}
