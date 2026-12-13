# MySQL-specific code inventory (Scheduled #15)

Taken on 2026-12-13 from `main` after PRs #84 to #88. It lists every place that still depends on MySQL or MariaDB, so the PostgreSQL port (#15, #49) and the sidecar removal (#46) can be planned against a complete list. Re-run the commands at the end to refresh it.

## Already PostgreSQL-ready

- **Laravel schema:** all migrations in `core/database/migrations` run on PostgreSQL 16 (`postgres-install` CI job, PR #84). `unsigned` columns in migrations are accepted by Laravel's PostgreSQL grammar and need no change.
- **Site content:** `php artisan scheduled:seed-postgres` loads the installer's content into PostgreSQL (PR #84).
- **Booking claim ledger:** `RedeemLedger` uses `ON CONFLICT` and is tested on PostgreSQL in CI (#53, closed).
- **Admin backup:** `App\Support\Backup\DatabaseDump` uses `pg_dump` on PostgreSQL and `mysqldump` on MySQL (PRs #85, #87).
- **Schema readers:** `private/booking-sidecar/BookingDatabaseCapabilityReader.php` and `BookingSchemaColumnsReader.php` use `current_schema()`.

## Still MySQL-only in `core/`

| Area | File | What is MySQL-only | Planned replacement |
|---|---|---|---|
| Web installer | `core/app/Support/Install/LegacySqlImporter.php` | `mysqli` connection, `DATABASE()`, loads `installer/database.sql` (a MySQL dump) | Retire the web importer for unified mode; install with `migrate` + `scheduled:seed-postgres` (#49 item 2) |
| Web installer | `core/app/Support/Install/InstallationDatabaseLock.php` | `mysqli`, `DATABASE()`, `GET_LOCK()` | `pg_advisory_lock()` through PDO |
| Web installer | `core/app/Support/Install/DatabaseConnectionIdentity.php` | `mysqli`, `DATABASE()`, `@@hostname` | `current_database()`, `inet_server_addr()` |
| Booking catalogue | `core/app/Booking/NativeCleantoCatalogue.php` | `SELECT DATABASE()` as the tenant database identity | Company identity from `company_id` (Central #5), not the database name |
| Diagnostics | `core/app/Booking/Diagnostics/BookingSchemaSnapshot.php` | `DATABASE()` with `information_schema` | `current_schema()` |

The `@@` hits in `core/app/Http/Controllers/Payment/**/PaytmController.php` are Paytm's own field separators, not SQL, and need no change.

## Still MySQL-only in `private/booking-sidecar/` (removed by #46)

| Pattern | Files |
|---|---|
| `DATABASE()` | `BookingDatabaseLookup.php`, `BookingDatabaseSchemaAudit.php`, `BookingLiveWriteSnapshot.php`, `BookingTenantDatabase.php`, `CleantoServiceAdministration.php`, `CleantoServiceUnitAdministration.php`, `CleantoStaffAdministration.php` |
| `GET_LOCK()` / `RELEASE_LOCK()` | `BookingLockManager.php` |
| `FIND_IN_SET()` | `BookingConflictReadbackSql.php`, `BookingOwnerFilters.php`, `BookingStaff.php`, `CleantoStaffAdministration.php` |
| `ENGINE=`, `AUTO_INCREMENT` | `BookingWriteSchema.php`, `migrations/0001_titan_booking_requests.sql` |
| `INFORMATION_SCHEMA.STATISTICS`, `ENGINE` column reads | `BookingDatabaseSchemaAudit.php`, `BookingLiveWriteSnapshot.php` |

`FIND_IN_SET` works on comma-separated staff ids. The PostgreSQL equivalent is `? = ANY(string_to_array(col, ','))`, but the better fix is a join table, which #46 brings in with the Laravel booking models.

## Still MySQL-only in `private/cleanto/` (legacy Cleanto app, removed by #46)

- **130 files** use `mysqli` directly: `objects/` (36), `assets/lib/` (32), `api/` (25), `admin/` (20), the top level (8), `front/` (6), `staff/` (1) and `extension/` (2).
- Schema files use `ENGINE=` and `AUTO_INCREMENT` (3 files). Queries use `GROUP_CONCAT` (1 file), `FIND_IN_SET` (2), `CURDATE()` (2), `SHOW TABLES` (1) and `SHOW COLUMNS` (1).

This code is not worth porting statement by statement. #46 replaces it with the Laravel booking runtime, which already runs on PostgreSQL.

## Installer data

- `installer/database.sql` is a MySQL dump (backtick quoting, `ENGINE=`, `AUTO_INCREMENT`, hex literals). It stays as the content source. `PostgresSeedImporter` reads it into PostgreSQL without running it as SQL.

## Tests and tooling that need MySQL

- `integration/mysql/`, `integration/mysql-tests/`: lock and contention probes (`GET_LOCK`). These move to `pg_advisory_lock` with the sidecar removal.
- Six other `integration/` scripts call `DATABASE()` or build MySQL schemas (`ENGINE=`, `AUTO_INCREMENT`). None run in CI.

## Refresh

```
grep -rnF -e 'DATABASE()' -e 'GET_LOCK' -e 'FIND_IN_SET' -e 'GROUP_CONCAT' -e 'ENGINE=' -e 'AUTO_INCREMENT' -e 'mysqli' -e 'SHOW TABLES' -e 'SHOW COLUMNS' -e 'CURDATE' core/app private installer integration --include=*.php --include=*.sql
```
