<?php

declare(strict_types=1);

namespace App\Domains\Leases\Services;

use App\Domains\Files\Models\FileItem;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ContractGenerator — the versioned contract builder (Phase R6, FINAL-
 * INTEGRATED-SCHEMA §2.7.4): composes the terms snapshot, renders the
 * contract through the PDF engine seam (Gotenberg in production, a
 * deterministic fake in tests), stores the bytes through the kit file
 * system (file_items owned by the lease via the morph alias) and records
 * the SHA-256 integrity hash. Sequential versions from 1 (UNIQUE(lease_id,
 * document_version)); a version that carries signatures is immutable —
 * a terms change is always a NEW version whose generation voids the
 * superseded version's pending signatures (BR-55).
 */
class ContractGenerator
{
    public function __construct(
        private readonly ContractPdfEngine $engine,
        private readonly SignatureService $signatures,
    ) {}

    /**
     * Generate the next contract version for a lease.
     *
     * @param  array<string, mixed>  $termOverrides  only for pre-signature drafts
     *
     * @throws ValidationException when the lease is not in a generable state
     */
    public function generate(Lease $lease, User $actor, array $termOverrides = []): LeaseDocument
    {
        if ($termOverrides !== [] && ! $lease->documents()->exists()) {
            // Term overrides only apply to the FIRST generation; later
            // versions come from the lease row itself (reviseTerms).
            throw ValidationException::withMessages([
                'terms' => __('leases.lifecycle.term_overrides_only_on_draft'),
            ]);
        }

        return DB::transaction(function () use ($lease, $actor, $termOverrides): LeaseDocument {
            $version = ((int) $lease->documents()->max('document_version')) + 1;

            // Void the pending signatures of the superseded versions (BR-55).
            if ($version > 1) {
                $this->signatures->voidSuperseded($lease);
            }

            $snapshot = $this->buildTermsSnapshot($lease, $termOverrides);
            $html = $this->renderHtml($lease, $snapshot, $version, $actor);
            $bytes = $this->engine->render($html, 'Lease contract '.$lease->lease_reference.' v'.$version);

            $fileItem = FileItem::query()->create([
                'workspace_id' => $lease->workspace_id,
                'user_id' => $actor->id,
                'owner_type' => $lease->getMorphClass(),
                'owner_id' => $lease->id,
                'type' => FileItem::TYPE_FILE,
                'scope' => FileItem::SCOPE_PERSONAL,
                'name' => sprintf('lease-%s-v%d.pdf', $lease->lease_reference, $version),
                'mime_type' => 'application/pdf',
                'size' => strlen($bytes),
            ]);
            $fileItem->addMediaFromString($bytes)->usingFileName($fileItem->name)->toMediaCollection('file');

            $document = LeaseDocument::query()->create([
                'workspace_id' => $lease->workspace_id,
                'lease_id' => $lease->id,
                'document_version' => $version,
                'document_type' => 'contract',
                'terms_snapshot' => $snapshot,
                'file_item_id' => $fileItem->id,
                'document_hash' => hash('sha256', $bytes),
                'is_final' => false,
                'generated_at' => now(),
                'created_by_user_id' => $actor->id,
            ]);

            // Stamp the lease's first-generation timestamp.
            if ($lease->generated_at === null) {
                $lease->forceFill(['generated_at' => $document->generated_at])->save();
            }

            // The pending signature placeholders for both parties (one row
            // per role per version — UNIQUE(lease_document_id, signer_role)).
            $this->signatures->createPlaceholders($lease->refresh(), $document);

            return $document;
        });
    }

    /**
     * The exact agreed terms at this version — the snapshot the signed
     * document is audited against.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildTermsSnapshot(Lease $lease, array $overrides): array
    {
        return [
            'lease_reference' => $lease->lease_reference,
            'start_date' => $lease->start_date->toDateString(),
            'end_date' => $lease->end_date->toDateString(),
            'duration_months' => (int) $lease->duration_months,
            'monthly_rent' => (string) ($overrides['monthlyRent'] ?? $lease->monthly_rent),
            'advance_amount' => (string) ($overrides['advanceAmount'] ?? $lease->advance_amount),
            'security_deposit_amount' => (string) ($overrides['securityDepositAmount'] ?? $lease->security_deposit_amount),
            'currency_code' => $lease->currency_code,
            'payment_frequency' => $lease->payment_frequency,
            'owner_profile_id' => $lease->owner_profile_id,
            'client_profile_id' => $lease->client_profile_id,
            'council_registration_ref' => $lease->council_registration_ref,
            'clause_notes' => 'Rent is due on the first day of each month. The security deposit is refundable subject to the approved deductions; early termination follows the management agreement.',
        ];
    }

    /**
     * The contract HTML — a self-contained document the PDF engine
     * renders. Deliberately simple (no frontend dependency); the legal
     * wording template is a later-workstream polish.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function renderHtml(Lease $lease, array $snapshot, int $version, User $actor): string
    {
        $rows = '';

        foreach ($snapshot as $key => $value) {
            if ($key === 'clause_notes' || $value === null) {
                continue;
            }

            $label = ucwords(str_replace('_', ' ', (string) $key));
            $rows .= sprintf('<tr><th>%s</th><td>%s</td></tr>', htmlspecialchars($label, ENT_QUOTES), htmlspecialchars((string) $value, ENT_QUOTES));
        }

        $generatedAt = Carbon::now()->toIso8601String();
        $reference = htmlspecialchars($lease->lease_reference, ENT_QUOTES);

        return <<<HTML
            <!doctype html>
            <html>
            <head><meta charset="utf-8"><title>Lease {$reference} v{$version}</title>
            <style>
                body { font-family: sans-serif; margin: 40px; }
                h1 { font-size: 20px; } table { border-collapse: collapse; width: 100%; }
                th, td { border: 1px solid #999; padding: 6px 10px; text-align: left; font-size: 12px; }
                th { background: #eee; width: 35%; }
                footer { margin-top: 24px; font-size: 10px; color: #555; }
            </style></head>
            <body>
                <h1>Residential Lease Agreement — {$reference} (version {$version})</h1>
                <table>{$rows}</table>
                <p>The parties sign this agreement in the presence of the executing staff member.</p>
                <footer>Generated by HOUSING_4_RAAJJE on {$generatedAt} by staff #{$actor->id}.</footer>
            </body>
            </html>
            HTML;
    }
}
