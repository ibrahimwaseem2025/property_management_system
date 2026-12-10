<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner profiles — the Property Owner's identity record (Phase 2). One row
 * per user (unique FK), created automatically when an owner registers and
 * manageable by Branch Manager / Admin staff.
 *
 * Sensitive fields (ID/passport + payout details) live in the same table but
 * are never logged and only ever leave the backend in a dedicated `sensitive`
 * payload for roles holding `view owner sensitive data` (or the owner
 * themself) — see OwnerProfileController.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_profiles', function (Blueprint $table): void {
            $table->id();
            // The owner's account. Unique: exactly one profile per user, and
            // the profile dies with the user (it has no meaning without one).
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            // Contact information.
            $table->string('phone', 30)->nullable();
            $table->string('alt_phone', 30)->nullable();
            $table->string('address')->nullable();
            $table->string('island', 120)->nullable();

            // Identification — Maldives national ID or a foreign passport.
            $table->string('id_type', 20)->default('national_id'); // national_id | passport
            $table->string('id_number', 60)->nullable();
            // Globally unique when present: an ID document identifies exactly
            // one person across the whole platform, not per workspace.
            $table->unique('id_number');
            $table->date('id_expiry_date')->nullable();

            // Payout details for rent disbursement.
            $table->string('payout_method', 20)->default('bank_transfer'); // bank_transfer | cash
            $table->string('bank_name', 120)->nullable();
            $table->string('bank_account_number', 60)->nullable();
            $table->string('bank_account_holder', 120)->nullable();
            $table->string('payout_notes', 500)->nullable();

            $table->timestamps();

            // Listing pages filter by island.
            $table->index('island');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_profiles');
    }
};
