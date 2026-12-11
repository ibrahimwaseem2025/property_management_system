<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identity registry — the canonical identity-document record per workspace
 * (master blueprint §4.1, implements AD-05). Owner and client profiles
 * reference it; the same person who is both Owner and Client legitimately
 * references the SAME row; two rows for the same document in one workspace
 * are impossible (BR-16).
 *
 * Sensitive-data design (AD-02):
 *  - `id_number_encrypted` — Laravel-encrypted via the IdentityVault's
 *    DEDICATED key (IDENTITY_ENCRYPTION_KEY, never APP_KEY directly).
 *  - `id_hash` — HMAC-SHA256 hex over "document_type\nnormalised number"
 *    keyed with a separate pepper (IDENTITY_BLIND_INDEX_KEY): the blind
 *    index for workspace-scoped lookups. Plaintext never rests here.
 *  - The hash column is excluded from serialization on the model and never
 *    appears in search, logs or exports.
 *
 * Rows are created only through the IdentityVault service (normalise → HMAC
 * → transactional find-or-create with unique-violation retry). No soft
 * delete — erasure is the separate controlled AD-07 workflow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_registry', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            // national_id | passport
            $table->string('document_type', 20);
            $table->text('id_number_encrypted');
            $table->char('id_hash', 64);
            // Phase 01 geography reference: where the document was issued.
            $table->foreignId('issuing_country_id')->nullable()->constrained('countries')->restrictOnDelete();
            $table->date('issued_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Anti-duplicate invariant (BR-16) per workspace.
            $table->unique(['workspace_id', 'document_type', 'id_hash'], 'identity_registry_workspace_type_hash_unique');
            // The workspace-safety anchor: children (profiles) build their
            // composite FKs against (workspace_id, id).
            $table->unique(['workspace_id', 'id'], 'identity_registry_workspace_id_id_anchor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_registry');
    }
};
