<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * lease_documents — the versioned contractual records (§2.7.4; absorbs the
 * docs' `lease_versions`). Sequential versions from 1 — UNIQUE(lease_id,
 * document_version) — with a SHA-256 integrity hash and a frozen terms
 * snapshot. A version that carries at least one signature can never be
 * edited or overwritten (service + model guard); a terms change is always
 * a NEW version whose generation voids the superseded version's pending
 * signatures (BR-55).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('lease_id');
            $table->unsignedSmallInteger('document_version');
            $table->string('document_type', 30)->default('contract');
            $table->json('terms_snapshot')->nullable();
            // The generated/signed PDF rides the kit file system (file_items);
            // losing a file must not delete the record.
            $table->foreignId('file_item_id')->nullable()->constrained('file_items')->nullOnDelete();
            // SHA-256 of the final file — set at generation, immutable.
            $table->char('document_hash', 64)->nullable();
            $table->boolean('is_final')->default(false);
            $table->timestamp('generated_at')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['lease_id', 'document_version']);
            $table->foreign(['workspace_id', 'lease_id'], 'lease_documents_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();

            $table->index(['workspace_id', 'lease_id', 'document_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_documents');
    }
};
