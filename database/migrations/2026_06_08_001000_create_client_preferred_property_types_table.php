<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client preferred property type — the preferred-location pivot (master
 * blueprint §6.5; delivers the approved client_preferred_locations part
 * supporting). Pure pivot on the client profile: composite PK, CASCADE both
 * ways, and the reverse-lookup index the R4 matching engine needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_preferred_property_types', function (Blueprint $table): void {
            $table->unsignedBigInteger('client_profile_id');
            $table->foreignId('property_type_id');
            $table->timestamp('created_at')->nullable();

            $table->primary(['client_profile_id', 'property_type_id']);
            $table->foreign('client_profile_id')->references('id')->on('client_profiles')->cascadeOnDelete();
            $table->foreign('property_type_id')->references('id')->on('property_types')->cascadeOnDelete();
            // Reverse lookup ("which clients prefer this property type?").
            $table->index('property_type_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_preferred_property_types');
    }
};
