<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Native booking schema, contract version 1 (Scheduled #58, #46).
 *
 * Every row belongs to one Central company (UUID). Child rows reference their
 * parent through (company_id, id), so a row can never point at another
 * company's location, service or staff member. On PostgreSQL every table has
 * forced row level security keyed on the transaction setting titan.company_id,
 * which App\Booking\Database\CanonicalCompanyTransaction sets.
 */
return new class extends Migration
{
    private const TABLES = [
        'booking_locations', 'booking_services', 'booking_staff', 'booking_staff_services',
        'booking_weekly_hours', 'booking_time_off', 'booking_holds', 'booking_bookings',
    ];

    public function up(): void
    {
        Schema::create('booking_locations', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->uuid('company_id');
            $t->string('name', 160);
            $t->string('timezone', 64);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'id']);
        });

        Schema::create('booking_services', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->uuid('company_id');
            $t->unsignedBigInteger('location_id');
            $t->string('name', 160);
            $t->unsignedSmallInteger('duration_minutes');
            $t->unsignedSmallInteger('slot_interval_minutes')->default(30);
            $t->unsignedSmallInteger('buffer_before_minutes')->default(0);
            $t->unsignedSmallInteger('buffer_after_minutes')->default(0);
            $t->unsignedSmallInteger('min_notice_minutes')->default(0);
            $t->unsignedSmallInteger('capacity')->default(1);
            $t->unsignedBigInteger('price_cents')->default(0);
            $t->char('currency', 3)->default('AUD');
            $t->unsignedInteger('version')->default(1);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'id']);
            $t->foreign(['company_id', 'location_id'])->references(['company_id', 'id'])->on('booking_locations');
        });

        Schema::create('booking_staff', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->uuid('company_id');
            $t->string('display_name', 160);
            $t->string('central_user_id', 191)->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'id']);
        });

        Schema::create('booking_staff_services', function (Blueprint $t) {
            $t->uuid('company_id');
            $t->unsignedBigInteger('staff_id');
            $t->unsignedBigInteger('service_id');
            $t->primary(['company_id', 'staff_id', 'service_id']);
            $t->foreign(['company_id', 'staff_id'])->references(['company_id', 'id'])->on('booking_staff')->cascadeOnDelete();
            $t->foreign(['company_id', 'service_id'])->references(['company_id', 'id'])->on('booking_services')->cascadeOnDelete();
        });

        Schema::create('booking_weekly_hours', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->uuid('company_id');
            $t->unsignedBigInteger('staff_id');
            $t->unsignedBigInteger('location_id');
            $t->unsignedTinyInteger('iso_weekday');
            $t->time('opens_at');
            $t->time('closes_at');
            $t->index(['company_id', 'staff_id', 'iso_weekday']);
            $t->foreign(['company_id', 'staff_id'])->references(['company_id', 'id'])->on('booking_staff')->cascadeOnDelete();
            $t->foreign(['company_id', 'location_id'])->references(['company_id', 'id'])->on('booking_locations')->cascadeOnDelete();
        });

        Schema::create('booking_time_off', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->uuid('company_id');
            $t->unsignedBigInteger('staff_id');
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->string('reason', 160)->nullable();
            $t->index(['company_id', 'staff_id', 'starts_at']);
            $t->foreign(['company_id', 'staff_id'])->references(['company_id', 'id'])->on('booking_staff')->cascadeOnDelete();
        });

        Schema::create('booking_holds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->unsignedBigInteger('service_id');
            $t->unsignedBigInteger('staff_id');
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->timestampTz('blocked_from');
            $t->timestampTz('blocked_until');
            $t->timestampTz('expires_at');
            $t->timestampTz('released_at')->nullable();
            $t->string('idempotency_key', 100);
            $t->char('request_hash', 64);
            $t->timestampTz('created_at');
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['company_id', 'staff_id', 'blocked_from']);
            $t->foreign(['company_id', 'service_id'])->references(['company_id', 'id'])->on('booking_services');
            $t->foreign(['company_id', 'staff_id'])->references(['company_id', 'id'])->on('booking_staff');
        });

        Schema::create('booking_bookings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->unsignedBigInteger('service_id');
            $t->unsignedBigInteger('staff_id');
            $t->unsignedBigInteger('location_id');
            $t->uuid('hold_id')->nullable();
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->timestampTz('blocked_from');
            $t->timestampTz('blocked_until');
            $t->string('status', 16);
            $t->string('customer_name', 160);
            $t->string('customer_email', 254);
            $t->string('customer_phone', 40)->nullable();
            $t->unsignedBigInteger('price_cents');
            $t->char('currency', 3);
            $t->string('idempotency_key', 100);
            $t->char('request_hash', 64);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedSmallInteger('contract_version')->default(1);
            $t->timestampTz('created_at');
            $t->timestampTz('updated_at');
            $t->timestampTz('cancelled_at')->nullable();
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['company_id', 'staff_id', 'blocked_from']);
            $t->index(['company_id', 'starts_at']);
            $t->foreign(['company_id', 'service_id'])->references(['company_id', 'id'])->on('booking_services');
            $t->foreign(['company_id', 'staff_id'])->references(['company_id', 'id'])->on('booking_staff');
            $t->foreign(['company_id', 'location_id'])->references(['company_id', 'id'])->on('booking_locations');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $checks = [
            "ALTER TABLE booking_services ADD CONSTRAINT booking_services_shape CHECK (duration_minutes BETWEEN 5 AND 1440 AND slot_interval_minutes BETWEEN 5 AND 1440 AND buffer_before_minutes <= 240 AND buffer_after_minutes <= 240 AND capacity BETWEEN 1 AND 100 AND currency ~ '^[A-Z]{3}$')",
            'ALTER TABLE booking_weekly_hours ADD CONSTRAINT booking_weekly_hours_shape CHECK (iso_weekday BETWEEN 1 AND 7 AND closes_at > opens_at)',
            'ALTER TABLE booking_time_off ADD CONSTRAINT booking_time_off_shape CHECK (ends_at > starts_at)',
            'ALTER TABLE booking_holds ADD CONSTRAINT booking_holds_shape CHECK (ends_at > starts_at AND blocked_from <= starts_at AND blocked_until >= ends_at)',
            "ALTER TABLE booking_bookings ADD CONSTRAINT booking_bookings_shape CHECK (ends_at > starts_at AND blocked_from <= starts_at AND blocked_until >= ends_at AND status IN ('confirmed','cancelled') AND (status = 'cancelled') = (cancelled_at IS NOT NULL))",
        ];
        foreach ($checks as $sql) {
            DB::statement($sql);
        }

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY {$table}_company ON {$table} "
                ."USING (company_id = NULLIF(current_setting('titan.company_id', true), '')::uuid) "
                ."WITH CHECK (company_id = NULLIF(current_setting('titan.company_id', true), '')::uuid)");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
