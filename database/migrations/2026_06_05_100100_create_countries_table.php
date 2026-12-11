<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Countries — ISO 3166-1 reference data (master blueprint §3.1).
 *
 * GLOBAL reference data: no workspace_id. Every workspace shares one
 * authoritative country list (later phases use it for identity issuing
 * countries and client nationality). Seeded by GeographySeeder; there is
 * deliberately no CRUD UI in this phase.
 *
 * `iso_code` (alpha-2) is the unique business key; `iso3_code` (alpha-3) is
 * optional legacy/interop convenience and nullable on purpose.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->char('iso_code', 2)->unique();
            $table->char('iso3_code', 3)->nullable();
            $table->string('name', 100);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('countries');
    }
};
