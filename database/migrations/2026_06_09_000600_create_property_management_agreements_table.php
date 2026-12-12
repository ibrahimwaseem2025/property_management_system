<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * property_management_agreements — the mandate under which the company
 * manages a property (FINAL-INTEGRATED-SCHEMA §2.3.6) and the FEE-RULE
 * SOURCE the R7 management_fees must honour. Per U5 there is NO universal
 * commission: fee_type/fee_value are captured per agreement (percentage or
 * fixed monthly amount), and fee calculation snapshots the active
 * agreement's terms.
 *
 * Effective ranges for one property must not overlap — enforced by the
 * writing service (assertNoAgreementOverlap), the authoritative rule for a
 * workflow that mixes drafts and amends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_management_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('owner_profile_id'); // mandating owner; multi-party mandates = additive pivot later
            $table->string('agreement_reference', 60);
            $table->string('status', 30)->default('draft');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->text('management_scope')->nullable();
            $table->string('fee_type', 30)->nullable();
            $table->decimal('fee_value', 12, 2)->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'agreement_reference']);
            $table->foreign(['workspace_id', 'property_id'], 'property_management_agreements_workspace_property_fk')
                ->references(['workspace_id', 'id'])
                ->on('properties')
                ->restrictOnDelete();
            $table->foreign(['workspace_id', 'owner_profile_id'], 'property_management_agreements_workspace_owner_fk')
                ->references(['workspace_id', 'id'])
                ->on('owner_profiles')
                ->restrictOnDelete();

            $table->index(['workspace_id', 'property_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_management_agreements');
    }
};
