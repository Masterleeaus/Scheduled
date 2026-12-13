<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Highest session generation Titan Central has revoked, per company and Logto subject (signed session_revoked
 * events, Central issues #6 and #102). Scheduled sessions opened through Central at a lower generation are ended.
 * Holds a SHA-256 digest of the subject only, never a token or profile data.
 * Forward-only: dropping it would let revoked sessions continue.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('central_session_revocations', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->char('central_organisation_id', 36);
            $table->char('subject_sha256', 64);
            $table->unsignedBigInteger('generation');
            $table->timestamps();
            $table->unique(['central_organisation_id', 'subject_sha256'], 'central_session_revocations_identity_unique');
        });
    }

    public function down(): void
    {
        // Forward-only by design.
    }
};
