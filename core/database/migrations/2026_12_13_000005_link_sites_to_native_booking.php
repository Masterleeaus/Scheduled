<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public booking on the native core (Scheduled #46, #47).
 *
 * A business tenant is linked to one Central company by the built-in administrator. A tenant owner
 * then switches native booking on for one of the tenant's sites on one verified, active hostname.
 * The public booking routes find the company only through that chain, never from the request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('titan_business_tenants', function (Blueprint $t) {
            $t->uuid('central_organisation_id')->nullable()->unique();
        });

        Schema::create('booking_native_sites', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('site_id')->unique();
            $t->unsignedBigInteger('tenant_id')->index();
            $t->string('hostname', 253)->unique();
            $t->boolean('enabled')->default(false);
            $t->timestamps();
            $t->foreign('site_id')->references('id')->on('titan_sites')->onDelete('cascade');
            $t->foreign('tenant_id')->references('id')->on('titan_business_tenants')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_native_sites');
        Schema::table('titan_business_tenants', function (Blueprint $t) {
            $t->dropUnique(['central_organisation_id']);
            $t->dropColumn('central_organisation_id');
        });
    }
};
