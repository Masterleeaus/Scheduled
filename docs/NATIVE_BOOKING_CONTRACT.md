# Native booking contract, version 1 (Scheduled #58)

Scheduled is the one booking authority for each Central company. This document describes the
PostgreSQL-native core in `core/app/Booking/Native/`. It replaces the Cleanto sidecar for new work
(#46). Owners reach it through the JSON API below; the public website and admin screens move onto it next.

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

## Owner HTTP API (`/user/bookings`)

JSON in and out. The routes sit behind `auth`, `userstatus` and `central.session:bookings:read`. The company is
the `organisation_id` of the session that Titan Central opened; a session opened by local login gets
`403 {"error":"central_session_required"}`. Writes are limited to 60 a minute and leave an audit line
(`native_booking.*`) with the company and user.

| Method and path | Does |
| --- | --- |
| `GET /user/bookings/catalogue` | locations, services, staff with their services and weekly hours |
| `POST /user/bookings/locations` | `{name, timezone}` |
| `POST /user/bookings/services` | `{location_id, name, duration_minutes, slot_interval_minutes?, buffer_before_minutes?, buffer_after_minutes?, min_notice_minutes?, capacity?, price_cents?, currency?}` |
| `POST /user/bookings/services/{id}/archive` | stop offering a service; its bookings stay |
| `POST /user/bookings/staff` | `{display_name, central_user_id?}` |
| `POST /user/bookings/staff/{id}/services` | `{service_ids: [...]}`, replaces the list |
| `POST /user/bookings/staff/{id}/hours` | `{location_id, hours: [{iso_weekday, opens: "HH:MM", closes: "HH:MM"}]}`, replaces that location's hours |
| `POST /user/bookings/staff/{id}/time-off` | `{starts_at, ends_at, reason?}` |
| `POST /user/bookings/staff/{id}/archive` | stop offering a staff member |
| `GET /user/bookings/availability?service_id=&date=&staff_id=` | free slots |
| `GET /user/bookings?from=&to=&status=` | bookings starting on those local dates (31 days at most) |
| `POST /user/bookings/holds` | hold a slot |
| `POST /user/bookings` | commit (201, or 200 when replayed) |
| `GET /user/bookings/{id}` | one booking |
| `POST /user/bookings/{id}/cancel` | `{version}` |

Errors map to HTTP status: `invalid_request` 422, `not_found` 404, and the rest 409.

### Errors (`App\Booking\Native\BookingError::$reason`)

`invalid_request`, `not_found`, `slot_unavailable`, `idempotency_conflict`, `hold_invalid`,
`version_conflict`, `already_cancelled`. Another company's rows always read as `not_found`.

## Public website booking (`/titan-booking/v2`)

A business's own website books on the native core. The company is never taken from the request
body: `App\Booking\Native\NativePublicSite` follows the request's hostname to a
`booking_native_sites` row that is switched on, checks that the hostname is a verified and active
domain of that site, and that the site's business is active and linked to a Central company.
Anything else answers `404 booking_not_available`.

Setting it up (admin, JSON):

| Route | Who | What |
| --- | --- | --- |
| `POST /admin/business-tenants/{tenant}/central-company` | built-in administrator only | `{"central_organisation_id": "<uuid>"}` links the business; `null` unlinks it and switches its sites off. One Central company links to one business. |
| `POST /admin/business-tenants/{tenant}/sites/{site}/native-booking` | owner of that business | `{"hostname": "...", "enabled": true}` switches booking on for a verified, active hostname of that site, once the business is linked. |

Public routes (CSRF protected, `Cache-Control: no-store`):

| Route | Limit | Notes |
| --- | --- | --- |
| `GET /titan-booking/v2/catalogue` | 30/min | services with location time zone, staff names; no Central user ids |
| `GET /titan-booking/v2/availability?service_id=&date=[&staff_id=]` | 20/min | same answer as the owner API |
| `POST /titan-booking/v2/holds` | 10/min | always the default ten-minute hold; a caller's `ttl_seconds` is ignored |
| `POST /titan-booking/v2/bookings` | 5/min | idempotent on `idempotency_key`; 201 new, 200 replay |

Each public booking leaves a `native_booking.public.booking.committed` audit line; linking, a refused
link and switching a site on or off leave `native_booking.tenant_link.*` and `native_booking.site.*`.

## Evidence

- `integration/tests/pgsql_native_booking.php` (CI job `postgres-install`): 46 checks, including
  daylight-saving days in Melbourne, company isolation under row level security and an eight-process
  race for one slot.
- `tests/native_booking_slot_planner_test.php` (CI job `test`): slot arithmetic without a database.
- `integration/tests/pgsql_owner_booking_api.php` (CI job `postgres-install`): the owner API through the real HTTP stack, with Central sessions, local-login refusal, another company, revocation and audit lines.
- `integration/tests/pgsql_public_native_booking.php` — linking, switching on, host isolation, hold limits, booking, replay, suspension and unlinking, audit (runs in CI).
