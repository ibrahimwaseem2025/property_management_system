<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property types — global reference data (master blueprint §5.1). The
 * vocabulary property registrations and client preferences classify against:
 * apartment, flat, house, commercial_unit (seeded). No workspace_id — like
 * the geography tables, this is shared reference data managed through
 * seeders, not per-workspace CRUD.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_types', function (Blueprint $table): void {
            $table->id();
            // Stable business key — pivots and filters reference the code,
            // display uses the name. Unique globally, never re-seeded.
            $table->string('code', 40)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_types');
    }
};
