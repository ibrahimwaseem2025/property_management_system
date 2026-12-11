<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local areas — wards, districts and neighbourhoods inside an island (master
 * blueprint §3.4): "Henveiru", "Maafannu" on Malé, the Hulhumalé phases on
 * Hulhumalé. GLOBAL reference data — gives property addresses (later phases)
 * precision below the island level.
 *
 * Names are unique within their island (`unique(island_id, name)`), mirroring
 * the islands rule. `name_dv` stays NULL until an authoritative Dhivehi
 * source is provided.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('local_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('island_id')->constrained('islands')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('name_dv', 150)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['island_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_areas');
    }
};
