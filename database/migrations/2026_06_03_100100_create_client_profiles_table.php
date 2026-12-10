<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client profiles — the Client / Tenant identity record (Phase 2): contact
 * info, demographics, rental budget and preferences. One row per user
 * (unique FK); created automatically when a client registers, managed by
 * front-desk and property staff, editable by the client themself.
 *
 * Unlike branches, client profiles are not workspace-scoped rows — they
 * belong 1:1 to a user. Workspace isolation comes from the route context
 * (the profile's user must be a member of the active workspace) enforced in
 * ClientProfileController.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            // Contact information.
            $table->string('phone', 30)->nullable();
            $table->string('alt_phone', 30)->nullable();

            // Demographics.
            $table->date('date_of_birth')->nullable();
            $table->string('nationality', 80)->nullable();
            $table->unsignedInteger('household_size')->nullable();

            // Rental requirements.
            $table->text('preferred_islands')->nullable();
            $table->unsignedSmallInteger('min_bedrooms')->nullable();
            $table->unsignedSmallInteger('max_bedrooms')->nullable();
            $table->string('furnished', 20)->default('any'); // any | furnished | unfurnished
            $table->decimal('max_rent_budget', 12, 2)->nullable();
            $table->char('currency', 3)->default('MVR');
            $table->text('notes')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_profiles');
    }
};
