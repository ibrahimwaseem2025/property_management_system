<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Atolls — the 19 administrative atoll divisions of the Maldives (master
 * blueprint §3.2). GLOBAL reference data: no workspace_id, no FKs — the top
 * of the location hierarchy `atolls → islands → local_areas`.
 *
 * `code` holds the canonical administrative abbreviation (HA, HD, K, …) when
 * one exists; `name_dv` is left NULL until populated from an authoritative
 * Dhivehi source (never invented — see the phase log).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atolls', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('name_dv', 150)->nullable();
            $table->string('code', 20)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atolls');
    }
};
