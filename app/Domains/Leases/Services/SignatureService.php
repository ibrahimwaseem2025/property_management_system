<?php

declare(strict_types=1);

namespace App\Domains\Leases\Services;

use App\Domains\Files\Models\FileItem;
use App\Domains\Leases\Enums\LeaseSignatureStatus;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Exceptions\InvalidLeaseTransition;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Models\LeaseStatusHistory;
use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * SignatureService — the dual-signature evidence walk (Phase R6, FINAL-
 * INTEGRATED-SCHEMA §2.7.5): typed/drawn signing with a hash-match check,
 * the version-bump voiding (BR-55), and the both-signed completion that
 * stamps fully_signed_at (BR-56 — the activation gate).
 *
 * SIGNER BINDING: only the lease party's own user may sign the row (the
 * policy checks ownership; the service re-asserts the identity match —
 * no proxy signing, even for staff).
 *
 * PLACEHOLDERS: created by the ContractGenerator/LeaseLifecycle walk when
 * a document is issued — one row per role per version
 * (UNIQUE(lease_document_id, signer_role)), status `pending`.
 */
class SignatureService
{
    /**
     * Create the pending placeholders for both parties on a document
     * (called by the generation walk).
     */
    public function createPlaceholders(Lease $lease, LeaseDocument $document): void
    {
        $pairs = [
            'owner' => ['user_id' => $lease->ownerProfile->user_id, 'profile' => $lease->owner_profile_id],
            'client' => ['user_id' => $lease->clientProfile->user_id, 'profile' => $lease->client_profile_id],
        ];

        foreach ($pairs as $role => $pair) {
            $existing = LeaseSignature::query()
                ->where('lease_document_id', $document->id)
                ->where('signer_role', $role)
                ->first();

            if ($existing !== null) {
                continue;
            }

            // The evidence columns (document_hash_at_signing, status) are
            // lifecycle-owned — forceFill is the placeholder's write path.
            (new LeaseSignature)->forceFill([
                'workspace_id' => $lease->workspace_id,
                'lease_id' => $lease->id,
                'lease_document_id' => $document->id,
                'signer_user_id' => (int) $pair['user_id'],
                'owner_profile_id' => $role === 'owner' ? (int) $pair['profile'] : null,
                'client_profile_id' => $role === 'client' ? (int) $pair['profile'] : null,
                'signer_role' => $role,
                'document_hash_at_signing' => $document->document_hash,
                'status' => LeaseSignatureStatus::Pending->value,
            ])->save();
        }
    }

    /**
     * Sign a pending row: typed or drawn. The document hash must match the
     * recorded one (tamper guard); the signer must be the party itself;
     * the lease must be in a signable state. After the flip: the document
     * freezes (is_final), the lease walks to partially_signed, and the
     * both-signed completion stamps fully_signed_at.
     *
     * @param  array<string, mixed>  $payload  method|typedName|drawnPng|ipAddress|userAgent|consentTextVersion
     *
     * @throws InvalidLeaseTransition on identity/hash/state breaches
     * @throws Throwable on database failure
     */
    public function sign(LeaseSignature $signature, User $signer, array $payload): LeaseSignature
    {
        $this->assertSignable($signature, $signer);

        return DB::transaction(function () use ($signature, $signer, $payload): LeaseSignature {
            $method = $payload['method'] ?? 'typed_name';

            $update = [
                'signature_method' => $method,
                'signed_at' => now(),
                'ip_address' => $payload['ipAddress'] ?? null,
                'user_agent' => $payload['userAgent'] ?? null,
                'consent_text_version' => $payload['consentTextVersion'] ?? null,
                'status' => 'signed',
            ];

            if ($method === 'typed_name') {
                $typedName = trim((string) ($payload['typedName'] ?? ''));
                if ($typedName === '') {
                    throw InvalidLeaseTransition::because('A typed signature needs the legal name.');
                }
                $update['typed_name'] = $typedName;
            } else {
                $drawn = (string) ($payload['drawnPng'] ?? '');
                if ($drawn === '') {
                    throw InvalidLeaseTransition::because('A drawn signature needs the signature image.');
                }

                $fileItem = FileItem::query()->create([
                    'workspace_id' => $signature->workspace_id,
                    'user_id' => $signer->id,
                    'owner_type' => $signature->getMorphClass(),
                    'owner_id' => $signature->id,
                    'type' => FileItem::TYPE_FILE,
                    'scope' => FileItem::SCOPE_PERSONAL,
                    'name' => sprintf('signature-lease-%d-%s.png', $signature->lease_id, $signature->signer_role),
                    'mime_type' => 'image/png',
                    'size' => strlen($drawn),
                ]);
                $fileItem->addMediaFromString(base64_decode($drawn, true) ?: $drawn)
                    ->usingFileName($fileItem->name)
                    ->toMediaCollection('file');

                $update['signature_file_item_id'] = $fileItem->id;
            }

            $signature->forceFill($update)->save();

            $lease = $signature->lease()->first();
            $document = $signature->document()->first();

            // The signed version freezes at the FIRST signature.
            if (! $document->is_final) {
                $document->forceFill(['is_final' => true])->save();
            }

            // The lease walks to partially_signed (a status move from
            // awaiting_signatures; idempotent if already there).
            if ($lease->status === LeaseStatus::AwaitingSignatures) {
                $from = $lease->status;
                $lease->forceFill(['status' => LeaseStatus::PartiallySigned])->save();

                LeaseStatusHistory::create([
                    'workspace_id' => $lease->workspace_id,
                    'lease_id' => $lease->id,
                    'old_status' => $from->value,
                    'new_status' => LeaseStatus::PartiallySigned->value,
                    'changed_by_user_id' => $signer->id,
                    'reason' => 'Signature recorded ('.$signature->signer_role.')',
                ]);
            }

            // BR-56: both roles signed the SAME final version → the gate
            // stamp. The status stays partially_signed; activation moves
            // it. Not a status transition — lease_status_history records
            // status moves only; the evidence lives in lease_signatures.
            $signedRoles = $document->signatures()
                ->where('status', 'signed')
                ->pluck('signer_role')
                ->unique();

            if ($signedRoles->contains('owner') && $signedRoles->contains('client') && $lease->fully_signed_at === null) {
                $lease->forceFill(['fully_signed_at' => now()])->save();
            }

            return $signature->refresh();
        });
    }

    /**
     * Decline a pending signature with a reason (the evidence stays).
     */
    public function decline(LeaseSignature $signature, User $signer, string $reason): LeaseSignature
    {
        $this->assertSignable($signature, $signer);

        if (trim($reason) === '') {
            throw InvalidLeaseTransition::because('A decline requires a reason.');
        }

        $signature->forceFill(['status' => 'declined', 'decline_reason' => $reason])->save();

        return $signature->refresh();
    }

    /**
     * BR-55: a version bump supersedes EVERY existing signature — pending
     * AND signed rows void (a status write; the rows and their evidence
     * are kept forever). The generation walk creates fresh placeholders
     * for the new version afterwards. A CANCELLED lease's rows stay
     * pending — the sign gate refuses them on the lease's state, and the
     * placeholder rows remain the untampered record of what was issued.
     */
    public function voidSuperseded(Lease $lease): int
    {
        return LeaseSignature::query()
            ->where('lease_id', $lease->id)
            ->whereIn('status', [LeaseSignatureStatus::Pending->value, LeaseSignatureStatus::Signed->value])
            ->update(['status' => LeaseSignatureStatus::Voided->value]);
    }

    // ── Guards ──────────────────────────────────────────────────────────────

    /**
     * The sign gate: pending row, signable lease, party identity match,
     * document-hash match.
     */
    private function assertSignable(LeaseSignature $signature, User $signer): void
    {
        if ($signature->status !== LeaseSignatureStatus::Pending) {
            throw InvalidLeaseTransition::because(
                "A '{$signature->status->value}' signature cannot be signed again.",
            );
        }

        $lease = $signature->lease()->first();

        $signable = in_array($lease?->status->value, [LeaseStatus::AwaitingSignatures->value, LeaseStatus::PartiallySigned->value], true);

        if (! $signable) {
            throw InvalidLeaseTransition::because(
                "The lease is '{$lease?->status->value}'; it is not out for signatures.",
            );
        }

        // The party identity: the row's signer user must BE the actor, and
        // the actor must be the lease party behind the row's role.
        if ((int) $signature->signer_user_id !== (int) $signer->id) {
            throw InvalidLeaseTransition::because('Only the addressed party can sign this row (no proxy signing).');
        }

        $expectedUserId = $signature->signer_role === 'owner'
            ? (int) ($lease->ownerProfile->user_id ?? 0)
            : (int) ($lease->clientProfile->user_id ?? 0);

        if ($expectedUserId !== (int) $signer->id) {
            throw InvalidLeaseTransition::because('The signer does not match the lease party behind this row.');
        }

        // Tamper guard: the hash recorded at issue must equal the document's.
        $document = $signature->document()->first();
        if ($document === null || $signature->document_hash_at_signing !== $document->document_hash) {
            throw InvalidLeaseTransition::because(
                'The document hash no longer matches the recorded one; the signature is refused.',
            );
        }
    }
}
