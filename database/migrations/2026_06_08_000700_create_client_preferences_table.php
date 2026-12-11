<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client preferences — structured search preferences (master blueprint
 * §6.4). The ONLY input the R4 matching engine reads (BR-15: the criteria
 * can never contain sex or date of birth). One is_default row per client
 * (backfilled from the profile snapshot columns), plus optional named saved
 * searches.
 *
 * The default-row uniqueness is a PARTIAL unique index
 * (client_profile_id WHERE is_default); the predicate literal is driver-
 * specific (PostgreSQL rejects a boolean compared to an integer), and the
 * service layer adds a friendly check on top.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            // Composite workspace-safe FK: a preference can never scope a
            // client profile of another workspace.
            $table->unsignedBigInteger('client_profile_id');
            $table->string('preference_name', 120)->nullable(); // NULL for the default row
            $table->unsignedSmallInteger('min_bedrooms')->nullable();
            $table->unsignedSmallInteger('max_bedrooms')->nullable();
            $table->decimal('min_budget', 12, 2)->nullable();
            $table->decimal('max_budget', 12, 2)->nullable();
            $table->char('currency', 3)->default('MVR');
            $table->string('furnished_preference', 20)->nullable(); // any | furnished | unfurnished
            $table->unsignedSmallInteger('preferred_lease_months')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->foreign(['workspace_id', 'client_profile_id'], 'client_preferences_workspace_profile_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();

            $table->index(['workspace_id', 'client_profile_id']);
        });

        // Partial unique — one default row per client. PostgreSQL types the
        // predicate strictly (boolean = integer is operator 42883), so emit
        // the engine-appropriate literal.
        $isDefault = DB::connection()->getDriverName() === 'pgsql'
            ? '"is_default" = true'
            : '"is_default" = 1';

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX "client_preferences_one_default_per_client" '
            .'ON "client_preferences" ("client_profile_id") WHERE %s',
            $isDefault,
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('client_preferences');
    }
};
