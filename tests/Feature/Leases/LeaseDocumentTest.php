<?php

declare(strict_types=1);

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Models\Branch;
use App\Domains\Files\Models\FileItem;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R6 — lease documents (FINAL-INTEGRATED-SCHEMA §2.7.4): versioned
 * contractual records with a SHA-256 integrity hash and a frozen terms
 * snapshot. A version that carries at least one signature is immutable; a
 * terms change is always a NEW version (BR-55) whose generation voids the
 * pending signatures of the superseded one.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->staff = User::factory()->create();
    $this->manager = User::factory()->create();
    // Deterministic contract bytes for the hash assertions (bound BEFORE
    // the lifecycle resolves its generator).
    app()->bind(ContractPdfEngine::class, fn () => new class implements ContractPdfEngine
    {
        public function render(string $html, string $title): string
        {
            return 'PDF-BYTES::'.sha1($html).'::'.strlen($html);
        }
    });

    $this->lifecycle = app(LeaseLifecycle::class);

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($unit)->published()->createOne(['monthly_rent' => '15000.00']);
    $this->ownerProfile = $this->listing->ownerProfile;
    $this->client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
});

function draftedLease(): array
{
    // Fresh application per call — this test drafts several leases. BR-33
    // holds ONE open application per (client, unit), so each call also
    // brings its own client.
    $client = ClientProfile::factory()->active()->inWorkspace(test()->workspace)->createOne(['phone_verified_at' => now()]);
    $listing = test()->listing;

    $application = RentalApplication::query()->make([])->forceFill([
        'workspace_id' => test()->workspace->id,
        'application_reference' => 'APP-DOC-'.str_pad((string) (RentalApplication::query()->count() + 1), 5, '0', STR_PAD_LEFT),
        'listing_id' => $listing->id,
        'property_unit_id' => $listing->property_unit_id,
        'client_profile_id' => $client->id,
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
        'advanceAmount' => '15000.00',
        'securityDepositAmount' => '15000.00',
    ]);

    return [$lease, $application];
}

it('generates document v1 with a terms snapshot, file and integrity hash', function () {
    [$lease] = draftedLease();
    $document = $this->lifecycle->generateContract($lease, $this->staff);

    expect($document->document_version)->toBe(1)
        ->and($document->document_type->value)->toBe('contract')
        ->and($document->is_final)->toBeFalse()
        ->and($document->generated_at)->not->toBeNull()
        ->and($document->created_by_user_id)->toBe($this->staff->id);

    // The terms snapshot freezes the exact agreed terms at this version.
    $snapshot = $document->terms_snapshot;
    expect($snapshot['monthly_rent'])->toBe('15000.00')
        ->and($snapshot['duration_months'])->toBe(12)
        ->and($snapshot['security_deposit_amount'])->toBe('15000.00')
        ->and($snapshot['advance_amount'])->toBe('15000.00')
        ->and($snapshot['start_date'])->toBe($lease->start_date->toDateString())
        ->and($snapshot['end_date'])->toBe($lease->end_date->toDateString())
        ->and($snapshot['currency_code'])->toBe('MVR');

    // The PDF rides the kit file system, owned by the lease (morph `lease`).
    $file = $document->fileItem;
    expect($file)->toBeInstanceOf(FileItem::class)
        ->and($file->owner_type)->toBe('lease')
        ->and($file->mime_type)->toBe('application/pdf')
        ->and($file->size)->toBeGreaterThan(0);

    // The hash is the SHA-256 of the exact rendered bytes.
    expect($document->document_hash)->toMatch('/^[0-9a-f]{64}$/');

    // The stored media carries the same bytes the hash was computed from.
    $stored = $file->getFirstMedia('file');
    expect($stored)->not->toBeNull()
        ->and(hash('sha256', (string) file_get_contents($stored->getPath())))->toBe($document->document_hash);
});

it('keeps versions sequential and unique per lease', function () {
    [$lease] = draftedLease();

    $v1 = $this->lifecycle->generateContract($lease, $this->staff);
    $v2 = $this->lifecycle->generateContract($lease, $this->staff);

    expect($v1->document_version)->toBe(1)
        ->and($v2->document_version)->toBe(2)
        ->and($lease->documents()->count())->toBe(2);

    // UNIQUE(lease_id, document_version) — a raw duplicate is refused.
    expect(fn () => DB::table('lease_documents')->insert([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $lease->id,
        'document_version' => 2,
        'document_type' => 'contract',
        'is_final' => false,
        'created_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('freezes a document once it carries a signature (immutability)', function () {
    [$lease] = draftedLease();

    $this->lifecycle->approve($lease, $this->manager);
    $this->lifecycle->sendForSignatures($lease, $this->staff);

    $document = $lease->documents()->sole();
    expect($document->is_final)->toBeTrue(); // frozen at first signature

    // Any attempt to rewrite the frozen version is refused (model guard).
    expect(fn () => $document->forceFill(['terms_snapshot' => ['monthly_rent' => '1.00']])->save())
        ->toThrow(RuntimeException::class)
        ->and(fn () => $document->forceFill(['document_hash' => str_repeat('a', 64)])->save())
        ->toThrow(RuntimeException::class);

    // The hash and snapshot survive unchanged.
    expect($document->refresh()->terms_snapshot['monthly_rent'])->toBe('15000.00')
        ->and($document->document_hash)->not->toBeNull();

    // A terms change is always a NEW version (the old one stays frozen).
    $this->lifecycle->reviseTerms($lease->refresh(), $this->staff, ['monthlyRent' => '14500.00']);
    expect($document->refresh()->terms_snapshot['monthly_rent'])->toBe('15000.00')
        ->and($lease->refresh()->documents()->count())->toBe(2);
});

it('hash integrity detects a tampered document (mismatch is surfaceable)', function () {
    [$lease] = draftedLease();

    $document = $this->lifecycle->generateContract($lease, $this->staff);
    $originalHash = $document->document_hash;

    // Tampering with the stored bytes does NOT change the recorded hash —
    // the verification accessor is the integrity surface.
    $media = $document->fileItem->getFirstMedia('file');
    $media->delete();

    expect($document->refresh()->document_hash)->toBe($originalHash)
        ->and($document->verifyIntegrity())->toBeFalse()
        ->and($document->verifyIntegrity($originalHash))->toBeFalse();

    // A fresh document verifies clean.
    [$freshLease] = draftedLease();
    $fresh = $this->lifecycle->generateContract($freshLease, $this->staff);
    expect($fresh->verifyIntegrity())->toBeTrue();
});

it('bumps the version and voids pending signatures on a terms revision (BR-55)', function () {
    [$lease] = draftedLease();

    $this->lifecycle->approve($lease, $this->manager);
    $this->lifecycle->sendForSignatures($lease, $this->staff);

    expect($lease->refresh()->status)->toBe(LeaseStatus::AwaitingSignatures)
        ->and($lease->documents()->sole()->signatures()->where('status', 'pending')->count())->toBe(2);

    // Terms edited while awaiting signatures: version up, pendings voided,
    // back to draft, approval cleared for re-approval.
    $this->lifecycle->reviseTerms($lease, $this->staff, ['monthlyRent' => '14500.00']);

    $lease = $lease->refresh();
    expect($lease->status)->toBe(LeaseStatus::Draft)
        ->and($lease->documents()->count())->toBe(2)
        ->and($lease->documents()->orderByDesc('document_version')->first()->terms_snapshot['monthly_rent'])->toBe('14500.00')
        ->and($lease->signatures()->where('status', 'pending')->count())->toBe(2)
        ->and($lease->signatures()->where('status', 'voided')->count())->toBe(2);

    // The voided rows are kept, never deleted (consent history).
    expect($lease->signatures()->count())->toBe(4);
});

it('anchors documents workspace-safely (composite child FK)', function () {
    [$lease] = draftedLease();
    $document = $this->lifecycle->generateContract($lease, $this->staff);
    $other = Workspace::factory()->create();

    expect(fn () => DB::table('lease_signatures')->insert([
        'workspace_id' => $other->id,
        'lease_id' => $lease->id,
        'lease_document_id' => $document->id,
        'signer_user_id' => $this->staff->id,
        'signer_role' => 'owner',
        'status' => 'pending',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});
