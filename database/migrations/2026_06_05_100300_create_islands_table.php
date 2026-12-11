<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Islands — the physical islands where properties live (master blueprint §3.3).
 *
 * GLOBAL reference data under the location hierarchy: an island belongs to
 * exactly one atoll; names are unique within their atoll (`unique(atoll_id,
 * name)` — the same island NAME may legitimately exist in two atolls, as in
 * the blueprint). Local areas (wards/neighbourhoods) hang off islands.
 *
 * Property registration (later phase) references islands directly, and
 * branch coverage (branch_service_areas, this phase) maps operational
 * branches to the islands they cover.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('islands', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('atoll_id')->constrained('atolls')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('name_dv', 150)->nullable();
            // Optional official island code; NULL until a canonical source is
            // provided — never invented.
            $table->string('island_code', 30)->nullable();
            // Reference rows can be retired without deleting them (history
            // that already referenced the island stays intact).
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['atoll_id', 'name']);
            $table->index(['atoll_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('islands');
    }
};
