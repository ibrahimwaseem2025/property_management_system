<?php

declare(strict_types=1);

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Exceptions\InvalidLeaseTransition;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Leases\Services\SignatureService;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * Phase R6 — signatures (FINAL-INTEGRATED-SCHEMA §2.7.5): dual-signature
 * evidence with pending placeholders created at generation, typed/drawn
 * methods, a hash-match check at signing, version-bump voiding, and the
 * fully_signed_at completion that gates activation (BR-56).
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->staff = User::factory()->create();
    $this->manager = User::factory()->create();
    $this->lifecycle = app(LeaseLifecycle::class);

    app()->bind(ContractPdfEngine::class, fn () => new class implements ContractPdfEngine
    {
        public function render(string $html, string $title): string
        {
            return 'PDF-BYTES-'.md5($html);
        }
    });

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($unit)->published()->createOne(['monthly_rent' => '15000.00']);
    $this->ownerProfile = $this->listing->ownerProfile;
    $this->client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
});

function leaseForSigning(): Lease
{
    $application = RentalApplication::query()->make([])->forceFill([
        'workspace_id' => test()->workspace->id,
        'application_reference' => 'APP-SIG-'.str_pad((string) RentalApplication::query()->count(), 5, '0', STR_PAD_LEFT),
        'listing_id' => test()->listing->id,
        'property_unit_id' => test()->listing->property_unit_id,
        'client_profile_id' => test()->client->id,
        'branch_id' => test()->branch->id,
        'source' => 'client_portal',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'approved',
        'submitted_at' => now(),
    ]);
    $application->save();

    $lease = test()->lifecycle->draftFromApplication($application, test()->staff, [
        'startDate' => now()->addDays(5)->toDateString(),
        'durationMonths' => 12,
        'monthlyRent' => '15000.00',
    ]);

    test()->lifecycle->approve($lease, test()->manager);
    test()->lifecycle->sendForSignatures($lease, test()->staff);

    return $lease->refresh();
}

function signRow(LeaseSignature $signature, array $payload = []): void
{
    $service = app(SignatureService::class);
    $method = $payload['method'] ?? 'typed_name';

    $service->sign($signature, $signature->signer, array_merge([
        'method' => $method,
        'typedName' => $method === 'typed_name' ? $signature->signer->fullName() : null,
        'ipAddress' => '10.0.0.15',
        'userAgent' => 'H4R Test Suite',
        'consentTextVersion' => '2026-06',
    ], $payload));
}

it('creates pending placeholders for both parties when signatures are requested', function () {
    $lease = leaseForSigning();

    $signatures = $lease->signatures()->get();
    expect($signatures)->toHaveCount(2)
        ->and($signatures->pluck('signer_role')->all())->toBe(['owner', 'client'])
        ->and($signatures->every(fn (LeaseSignature $s) => $s->status->value === 'pending'))->toBeTrue()
        ->and($signatures->every(fn (LeaseSignature $s) => $s->document_hash_at_signing === $lease->documents()->sole()->document_hash))->toBeTrue()
        // Signer identity: the lease party's user (owner profile / client profile).
        ->and($signatures->firstWhere('signer_role', 'owner')->signer_user_id)->toBe($this->ownerProfile->user_id)
        ->and($signatures->firstWhere('signer_role', 'client')->signer_user_id)->toBe($this->client->user_id);
});

it('signs with a typed name and stamps the evidence', function () {
    $lease = leaseForSigning();
    $signature = $lease->signatures()->where('signer_role', 'client')->sole();

    signRow($signature, ['method' => 'typed_name', 'typedName' => $signature->signer->fullName()]);

    expect($signature->refresh()->status->value)->toBe('signed')
        ->and($signature->signature_method->value)->toBe('typed_name')
        ->and($signature->typed_name)->toBe($signature->signer->fullName())
        ->and($signature->signed_at)->not->toBeNull()
        ->and($signature->ip_address)->toBe('10.0.0.15')
        ->and($signature->consent_text_version)->toBe('2026-06');

    // One signature in: the lease is partially signed, document frozen.
    expect($lease->refresh()->status)->toBe(LeaseStatus::PartiallySigned)
        ->and($lease->documents()->sole()->is_final)->toBeTrue()
        ->and($lease->fully_signed_at)->toBeNull();
});

it('registers a drawn signature through the kit file system', function () {
    $lease = leaseForSigning();
    $signature = $lease->signatures()->where('signer_role', 'client')->sole();

    // A real 1×1 PNG (valid bytes — the media pipeline decodes them).
    $service = app(SignatureService::class);
    $service->sign($signature, $signature->signer, [
        'method' => 'drawn',
        'drawnPng' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        'ipAddress' => '10.0.0.15',
        'userAgent' => 'H4R Test Suite',
        'consentTextVersion' => '2026-06',
    ]);

    expect($signature->refresh()->signature_method->value)->toBe('drawn')
        ->and($signature->signature_file_item_id)->not->toBeNull()
        ->and($signature->status->value)->toBe('signed');
});

it('stamps fully_signed_at when both parties sign the same final version (BR-56)', function () {
    $lease = leaseForSigning();
    $document = $lease->documents()->sole();

    signRow($document->signatures()->where('signer_role', 'owner')->sole());
    expect($lease->refresh()->fully_signed_at)->toBeNull();

    signRow($document->signatures()->where('signer_role', 'client')->sole());

    expect($lease->refresh()->fully_signed_at)->not->toBeNull()
        ->and($lease->status)->toBe(LeaseStatus::PartiallySigned)
        ->and($lease->signatures()->where('status', 'signed')->count())->toBe(2)
        // Both signatures carry the SAME document hash (same final version).
        ->and($lease->signatures()->pluck('document_hash_at_signing')->unique())->toHaveCount(1);
});

it('rejects a signature when the document hash mismatches (tamper guard)', function () {
    $lease = leaseForSigning();
    $signature = $lease->signatures()->where('signer_role', 'owner')->sole();

    // The recorded hash at signing no longer matches the document.
    $signature->forceFill(['document_hash_at_signing' => str_repeat('0', 64)])->save();

    expect(fn () => signRow($signature))
        ->toThrow(InvalidLeaseTransition::class)
        ->and($signature->refresh()->status->value)->toBe('pending');
});

it('binds the signature to the party identity (no proxy signing)', function () {
    $lease = leaseForSigning();
    $signature = $lease->signatures()->where('signer_role', 'owner')->sole();

    // A stranger (even staff) may never sign the owner's row.
    expect(fn () => app(SignatureService::class)->sign($signature, $this->staff, [
        'method' => 'typed_name',
        'typedName' => 'Fraudulent Name',
    ]))->toThrow(InvalidLeaseTransition::class)
        ->and($signature->refresh()->status->value)->toBe('pending');

    // The real party signs.
    signRow($signature);
    expect($signature->refresh()->status->value)->toBe('signed');
});

it('refuses a second signature on an already-signed row', function () {
    $lease = leaseForSigning();
    $signature = $lease->signatures()->where('signer_role', 'owner')->sole();

    signRow($signature);

    expect(fn () => signRow($signature->refresh()))
        ->toThrow(InvalidLeaseTransition::class)
        // UNIQUE(lease_document_id, signer_role) — one row per role anyway.
        ->and(fn () => LeaseSignature::query()->create([
            'workspace_id' => $this->workspace->id,
            'lease_id' => $lease->id,
            'lease_document_id' => $lease->documents()->sole()->id,
            'signer_user_id' => $this->ownerProfile->user_id,
            'owner_profile_id' => $this->ownerProfile->id,
            'signer_role' => 'owner',
            'status' => 'pending',
        ]))->toThrow(QueryException::class);
});

it('voids pending signatures when a version bump supersedes the document', function () {
    $lease = leaseForSigning();
    $document = $lease->documents()->sole();

    $signedRow = $document->signatures()->where('signer_role', 'client')->sole();
    signRow($signedRow);

    // Terms revision: new version, old pendings voided, lease back to draft.
    $this->lifecycle->reviseTerms($lease, $this->staff, ['monthlyRent' => '14200.00']);

    $lease = $lease->refresh();
    expect($lease->status)->toBe(LeaseStatus::Draft)
        ->and($document->refresh()->signatures()->whereKey($signedRow->id)->sole()->status->value)
        ->toBe('voided')
        ->and($lease->signatures()->where('status', 'pending')->count())->toBe(2);

    // The signed-then-voided row keeps its evidence (signed_at, method) —
    // voiding is a status write, never a mutation of the evidence columns.
    $voided = $document->refresh()->signatures()->whereKey($signedRow->id)->sole();
    expect($voided->signed_at)->not->toBeNull()
        ->and($voided->typed_name)->not->toBeNull();
});

it('declines a pending signature with a reason', function () {
    $lease = leaseForSigning();
    $signature = $lease->signatures()->where('signer_role', 'client')->sole();

    app(SignatureService::class)->decline($signature, $signature->signer, 'Term too short for our plans');

    expect($signature->refresh()->status->value)->toBe('declined')
        ->and($signature->decline_reason)->toBe('Term too short for our plans')
        ->and($lease->refresh()->fully_signed_at)->toBeNull();
});

it('completes activation exactly once under concurrent completion (race guard)', function () {
    Carbon::setTestNow();

    $lease = leaseForSigning();
    $document = $lease->documents()->sole();
    signRow($document->signatures()->where('signer_role', 'owner')->sole());
    signRow($document->signatures()->where('signer_role', 'client')->sole());

    $lease = $lease->refresh();
    expect($lease->fully_signed_at)->not->toBeNull();

    // Two "concurrent" activation attempts: the first wins, the second is
    // refused inside the transaction (conditional status guard).
    $results = [];
    foreach ([1, 2] as $attempt) {
        try {
            $this->lifecycle->activate($lease->refresh(), $this->staff);
            $results[] = 'ok';
        } catch (InvalidLeaseTransition $exception) {
            $results[] = 'refused';
        }
    }

    expect($results)->toBe(['ok', 'refused'])
        ->and($lease->refresh()->status)->toBe(LeaseStatus::Active)
        ->and($lease->statusHistory()->count())->toBeLessThanOrEqual(4);

    // The listing transitioned exactly once.
    expect($this->listing->refresh()->availability_status->value)->toBe('rented')
        ->and(ListingStatusHistory::query()->where('listing_id', $this->listing->id)->where('new_status', 'rented')->count())->toBe(1);
});

it('refuses signing against a lease that is not awaiting signatures', function () {
    $lease = leaseForSigning();
    // Cancel before anyone signs.
    $this->lifecycle->cancel($lease, $this->manager, 'Deal fell through');

    $signature = $lease->signatures()->where('signer_role', 'owner')->sole();
    expect(fn () => signRow($signature))
        ->toThrow(InvalidLeaseTransition::class)
        ->and($signature->refresh()->status->value)->toBe('pending');
});
