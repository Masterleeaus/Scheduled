# Native booking contract, version 1 (Scheduled #58)

Scheduled is the one booking authority for each Central company. This document describes the
PostgreSQL-native core in `core/app/Booking/Native/`. It replaces the Cleanto sidecar for new work
(#46); the HTTP routes and admin screens move onto it in later changes.

## Data

Migration `2026_12_13_000004_create_native_booking_tables` creates eight tables. Every row carries
`company_id` (the Central company UUID), and every child row points at its parent through
`(company_id, id)`, so a service cannot use another company's location and a booking cannot use another
company's staff.

| Table | Holds |
| --- | --- |
| `booking_locations` | name and IANA time zone, for example `Australia/Melbourne` |
| `booking_services` | duration, slot interval, buffers before and after, minimum notice, capacity, price in cents, currency, version |
| `booking_staff` | display name and optional Central user id |
| `booking_staff_services` | which staff member offers which service |
| `booking_weekly_hours` | local opening hours per staff member, location and ISO weekday (1 = Monday) |
| `booking_time_off` | absolute time ranges when a staff member is away |
| `booking_holds` | short-lived reservations during checkout |
| `booking_bookings` | confirmed and cancelled bookings |

On PostgreSQL each table has **forced row level security**. Rows are visible and writable only when the
transaction setting `titan.company_id` matches. `App\Booking\Database\CanonicalCompanyTransaction` sets it
for one transaction. The database role that the app uses must not be a superuser and must not have
`BYPASSRLS`. The company id must come from the signed-in Central membership, never from the request.

## Operations (`App\Booking\Native\NativeBookingEngine`)

| Call | Input | Result |
| --- | --- | --- |
| `availability(company, serviceId, 'YYYY-MM-DD', staffId?)` | a local calendar date | `slots[]` of `{staff_id, starts_at, ends_at}` in local time with offset |
| `hold(company, {service_id, staff_id, starts_at, idempotency_key, ttl_seconds?})` | ttl 60 to 1800, default 600 | hold with `expires_at` (UTC) |
| `commit(company, {service_id, staff_id, starts_at, idempotency_key, customer{name,email,phone?}, hold_id?})` | `starts_at` must carry an offset or `Z` | booking with `version` 1 |
| `cancel(company, bookingId, expectedVersion)` | the version the caller last saw | booking with status `cancelled` and the next version |
| `get(company, bookingId)` | | booking |

Every result carries `contract_version: 1`. Bookings and holds also carry `replayed`, which is true
when the same idempotency key and the same details were sent before.

### Rules

- A start is bookable only if it is on the service's slot grid inside the staff member's hours for that
  local date, is at least the minimum notice ahead, and its window (start minus the before-buffer to end
  plus the after-buffer) overlaps no time off, no booking or live hold of another service, and fewer than
  `capacity` bookings or live holds of the same service.
- Opening hours are local times. Slots step through absolute time, so on the day clocks go forward the
  skipped hour has no slots, and on the day clocks go back the repeated hour is offered twice, once in
  each offset.
- Writes for one staff member take a transaction-scoped advisory lock, then check the slot again. Of
  several customers racing for the last place, exactly one gets the booking and the rest get
  `slot_unavailable`.
- The same idempotency key with the same details returns the original result. The same key with
  different details is refused with `idempotency_conflict`.
- An expired or used hold is refused with `hold_invalid` and stops blocking its slot when it expires.

### Errors (`App\Booking\Native\BookingError::$reason`)

`invalid_request`, `not_found`, `slot_unavailable`, `idempotency_conflict`, `hold_invalid`,
`version_conflict`, `already_cancelled`. Another company's rows always read as `not_found`.

## Evidence

- `integration/tests/pgsql_native_booking.php` (CI job `postgres-install`): 46 checks, including
  daylight-saving days in Melbourne, company isolation under row level security and an eight-process
  race for one slot.
- `tests/native_booking_slot_planner_test.php` (CI job `test`): slot arithmetic without a database.
