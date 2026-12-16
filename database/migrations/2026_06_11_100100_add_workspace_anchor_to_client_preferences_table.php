<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the workspace-safety anchor `UNIQUE(workspace_id, id)` to
 * `client_preferences` (FINAL-INTEGRATED-SCHEMA §8 anchor list). The R1
 * migration shipped the table without it; R4's match_runs and
 * property_matches reference the preference rows through composite
 * workspace-safe FKs, which need the anchor to exist. Additive — the
 * composite adds no restriction on existing data (id is already the PK).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_preferences', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('client_preferences', function (Blueprint $table): void {
            $table->dropUnique(['workspace_id', 'id']);
        });
    }
};
