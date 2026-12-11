<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client preferred local area — the preferred-location pivot (master
 * blueprint §6.5; delivers the approved client_preferred_locations part
 * 2). Pure pivot on the client profile: composite PK, CASCADE both
 * ways, and the reverse-lookup index the R4 matching engine needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_preferred_local_areas', function (Blueprint $table): void {
            $table->unsignedBigInteger('client_profile_id');
            $table->foreignId('local_area_id');
            $table->timestamp('created_at')->nullable();

            $table->primary(['client_profile_id', 'local_area_id']);
            $table->foreign('client_profile_id')->references('id')->on('client_profiles')->cascadeOnDelete();
            $table->foreign('local_area_id')->references('id')->on('local_areas')->cascadeOnDelete();
            // Reverse lookup ("which clients prefer this local area?").
            $table->index('local_area_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_preferred_local_areas');
    }
};
