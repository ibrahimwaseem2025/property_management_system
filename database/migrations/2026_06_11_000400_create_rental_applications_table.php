<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * rental_applications — the client's formal request for a unit (§2.5.5).
 * The listing, unit, client and branch are snapshot composite FKs (RESTRICT
 * — an application is provenance for a possible lease); the status is the
 * ST-03 walk and stays OUT of the lease's vocabulary (converted_to_lease is
 * written ONLY by the lease service in R6).
 *
 * BR-33: one OPEN application per (client, unit) — a PARTIAL unique index
 * over the open statuses. The statement text is identical on SQLite and
 * PostgreSQL (dual-engine pattern, proven by the raw-insert test); the
 * service layer adds the friendly 422 on top.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('application_reference', 50);
            $table->unsignedBigInteger('listing_id');
            $table->unsignedBigInteger('property_unit_id');
            $table->unsignedBigInteger('client_profile_id');
            $table->unsignedBigInteger('branch_id');
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 15);
            $table->date('requested_start_date');
            $table->unsignedSmallInteger('requested_duration_months');
            $table->decimal('offered_monthly_rent', 12, 2)->nullable();
            $table->char('currency_code', 3)->default('MVR');
            $table->text('message')->nullable();
            $table->string('status', 30)->default('submitted');
            $table->timestamp('submitted_at');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decision_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'application_reference']);
            $table->foreign(['workspace_id', 'listing_id'], 'rental_applications_workspace_listing_fk')
                ->references(['workspace_id', 'id'])->on('property_listings')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_unit_id'], 'rental_applications_workspace_unit_fk')
                ->references(['workspace_id', 'id'])->on('property_units')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'rental_applications_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'branch_id'], 'rental_applications_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();

            $table->index(['workspace_id', 'status', 'submitted_at']);
            $table->index(['workspace_id', 'client_profile_id']);
            $table->index(['workspace_id', 'branch_id', 'status']);
        });

        // BR-33 — one open application per (client, unit). Identical syntax
        // on both engines; the friendly service check rides on top.
        DB::statement(
            'CREATE UNIQUE INDEX "rental_applications_one_open_per_client_unit" '
            .'ON "rental_applications" ("client_profile_id", "property_unit_id") '
            ."WHERE \"status\" IN ('submitted','under_review','additional_information_required','approved')",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_applications');
    }
};
