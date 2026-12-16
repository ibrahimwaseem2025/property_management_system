<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * lease_signatures — the dual-signature evidence (§2.7.5). Pending
 * placeholders are created when a document is generated; they flip to
 * signed/declined/voided — NEVER deleted (consent history). Signatures are
 * created as one row per role on each version (UNIQUE(lease_document_id,
 * signer_role)); the signer identity must match a lease party.
 *
 * `document_hash_at_signing` must equal the document's hash at signing —
 * a mismatch rejects the signature (tamper guard). A version bump voids
 * pending (and signed-for-a-superseded-version) rows: a status write, the
 * evidence columns stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_signatures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            // Denormalised lease reference for direct lease queries.
            $table->unsignedBigInteger('lease_id');
            $table->unsignedBigInteger('lease_document_id');
            $table->foreignId('signer_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('owner_profile_id')->nullable();
            $table->unsignedBigInteger('client_profile_id')->nullable();
            $table->string('signer_role', 30);
            $table->string('signature_method', 30)->nullable();
            $table->string('typed_name', 160)->nullable();
            $table->foreignId('signature_file_item_id')->nullable()->constrained('file_items')->nullOnDelete();
            $table->string('signature_reference', 150)->nullable();
            $table->char('document_hash_at_signing', 64)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('signed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('consent_text_version', 20)->nullable();
            $table->string('decline_reason', 255)->nullable();
            $table->timestamps();

            $table->foreign(['workspace_id', 'lease_id'], 'lease_signatures_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();
            $table->foreign(['workspace_id', 'lease_document_id'], 'lease_signatures_workspace_document_fk')
                ->references(['workspace_id', 'id'])->on('lease_documents')->restrictOnDelete();
            $table->foreign(['workspace_id', 'owner_profile_id'], 'lease_signatures_workspace_owner_fk')
                ->references(['workspace_id', 'id'])->on('owner_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'lease_signatures_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();

            // One signature row per role per document version.
            $table->unique(['lease_document_id', 'signer_role']);
            $table->index(['workspace_id', 'lease_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_signatures');
    }
};
