<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * property_media — gallery metadata OVER the kit's file_items
 * (FINAL-INTEGRATED-SCHEMA §2.3.7). The files themselves live in
 * `file_items` through the Files domain (the property is a FileOwner);
 * this table adds what file_items cannot express: gallery caption, display
 * order and the primary image — never a copy of the file.
 *
 * `file_item_id` is SET NULL: removing a file keeps the gallery row
 * historical. The composite FK to the property is CASCADE: the gallery is
 * presentation metadata and dies with the property itself (unlike the
 * RESTRICTed units/ownerships, which are business history).
 *
 * One primary image per property: partial UNIQUE(property_id) WHERE
 * is_primary (dual-engine syntax, as in R1's client_preferences).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_media', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('property_id');
            $table->foreignId('file_item_id')->nullable()->constrained('file_items')->nullOnDelete();
            $table->string('caption', 255)->nullable();
            $table->smallInteger('display_order')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'property_id'], 'property_media_workspace_property_fk')
                ->references(['workspace_id', 'id'])
                ->on('properties')
                ->cascadeOnDelete();

            $table->index(['workspace_id', 'property_id', 'display_order']);
        });

        // Partial unique — one primary image per property. PostgreSQL types the
        // predicate strictly (boolean = integer is operator 42883), so emit the
        // engine-appropriate literal.
        $isPrimary = DB::connection()->getDriverName() === 'pgsql'
            ? '"is_primary" = true'
            : '"is_primary" = 1';

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX "property_media_one_primary_per_property" '
            .'ON "property_media" ("property_id") WHERE %s',
            $isPrimary,
        ));
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS "property_media_one_primary_per_property"');
        Schema::dropIfExists('property_media');
    }
};
