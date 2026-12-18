<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Exceptions\InvalidInquiryTransition;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\InquiryStatusHistory;
use App\Domains\Acquisition\Services\InquiryLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase R4 — client inquiries (FINAL-INTEGRATED-SCHEMA §2.5.1–2.5.2): one
 * queue for portal inquiries and receptionist walk-ins.
 *
 *  - The identification invariant: an inquiry is identifiable EITHER by a
 *    linked client profile OR by contact name + (phone or email) — a
 *    contact-less, profile-less row is refused at the service boundary.
 *  - Branch routing is deterministic: explicit branch → the listing's
 *    branch → the client's registering branch → the workspace's first
 *    active branch (the receptionist queue is branch-owned).
 *  - Every transition writes one append-only history row; the walk is
 *    new → assigned → in_progress → converted|closed (ST map on the enum).
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    // A workspace with at least one branch — the queue's fallback lane.
    $this->branch = Branch::factory()->createOne([
        'workspace_id' => $this->workspace->id,
        'slug' => 'male',
        'name' => 'Malé',
    ]);
    $this->staff = User::factory()->create();
    $this->lifecycle = app(InquiryLifecycle::class);
});

function inquiryBranch(Workspace $workspace, string $slug = 'male'): Branch
{
    // Reuse the workspace's existing branch of that slug — the beforeEach
    // lane — instead of colliding with its UNIQUE(workspace_id, name).
    $existing = Branch::query()->where('workspace_id', $workspace->id)->where('slug', $slug)->first();
    if ($existing !== null) {
        return $existing;
    }

    return Branch::factory()->createOne([
        'workspace_id' => $workspace->id,
        'slug' => $slug,
        'name' => 'Malé',
    ]);
}

function publishedListingFor(Workspace $workspace): PropertyListing
{
    $branch = inquiryBranch($workspace);
    $property = Property::factory()->inWorkspace($workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();

    return PropertyListing::factory()->forUnit($unit)->published()->createOne();
}

function clientFor(Workspace $workspace): ClientProfile
{
    return ClientProfile::factory()
        ->active()
        ->inWorkspace($workspace)
        ->createOne();
}

// ── Identification invariant ────────────────────────────────────────────────

it('creates a portal inquiry identified by its client profile', function () {
    $client = clientFor($this->workspace);
    $listing = publishedListingFor($this->workspace);

    $inquiry = $this->lifecycle->create($this->workspace, [
        'clientProfile' => $client,
        'listing' => $listing,
        'source' => 'portal',
        'subject' => 'Interested in the 2BR flat',
        'message' => 'Is it still available from next month?',
    ], $this->staff);

    expect($inquiry->status)->toBe(InquiryStatus::New)
        ->and($inquiry->client_profile_id)->toBe($client->id)
        ->and($inquiry->listing_id)->toBe($listing->id)
        ->and($inquiry->property_id)->toBe($listing->property_id)
        ->and($inquiry->source->value)->toBe('portal')
        ->and($inquiry->inquiry_reference)->toMatch('/^INQ-ML-\d{5}$/')
        ->and(InquiryStatusHistory::query()->where('inquiry_id', $inquiry->id)->count())->toBe(1);
});

it('creates an anonymous walk-in identified by contact name and phone', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'walk_in',
        'contactName' => 'Aishath Manika',
        'contactPhone' => '+960 777-123456',
        'subject' => 'Walk-in: looking for a studio',
    ], $this->staff);

    expect($inquiry->client_profile_id)->toBeNull()
        ->and($inquiry->contact_name)->toBe('Aishath Manika')
        ->and($inquiry->contact_phone)->toBe('+960 777-123456');
});

it('accepts a contact email alone when the name is present', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'web',
        'contactName' => 'Hussain Rasheed',
        'contactEmail' => 'hussain@example.test',
    ], $this->staff);

    expect($inquiry->contact_email)->toBe('hussain@example.test');
});

it('refuses an inquiry that identifies nobody (no profile, no contact pair)', function () {
    expect(fn () => $this->lifecycle->create($this->workspace, [
        'source' => 'other',
        'subject' => 'Anonymous, unreachable',
    ], $this->staff))->toThrow(ValidationException::class);
});

it('refuses a contact name without any phone or email', function () {
    expect(fn () => $this->lifecycle->create($this->workspace, [
        'source' => 'phone',
        'contactName' => 'Name only, no channel',
    ], $this->staff))->toThrow(ValidationException::class);
});

it('links a client profile to an anonymous inquiry exactly once', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'walk_in',
        'contactName' => 'Ali Naseem',
        'contactPhone' => '+960 777-654321',
    ], $this->staff);

    $client = clientFor($this->workspace);
    $this->lifecycle->identify($inquiry, $client, $this->staff);

    expect($inquiry->refresh()->client_profile_id)->toBe($client->id);

    // "set once identified" — the link never re-points.
    $other = clientFor($this->workspace);
    expect(fn () => $this->lifecycle->identify($inquiry->refresh(), $other, $this->staff))
        ->toThrow(InvalidInquiryTransition::class)
        ->and($inquiry->refresh()->client_profile_id)->toBe($client->id);
});

// ── Branch routing ──────────────────────────────────────────────────────────

it('routes a portal inquiry to the listing branch by default', function () {
    $listing = publishedListingFor($this->workspace);
    $client = clientFor($this->workspace);

    $inquiry = $this->lifecycle->create($this->workspace, [
        'clientProfile' => $client,
        'listing' => $listing,
        'source' => 'portal',
        'contactName' => $client->user->fullName(),
        'contactPhone' => '+960 700-000000',
    ], $this->staff);

    expect($inquiry->branch_id)->toBe($listing->branch_id);
});

it('honours an explicitly routed branch over the listing branch', function () {
    $listing = publishedListingFor($this->workspace);
    $explicit = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
    ]);

    $inquiry = $this->lifecycle->create($this->workspace, [
        'listing' => $listing,
        'branch' => $explicit,
        'source' => 'walk_in',
        'contactName' => 'Walk-in at the other desk',
        'contactPhone' => '+960 700-111222',
    ], $this->staff);

    expect($inquiry->branch_id)->toBe($explicit->id);
});

it('routes a client inquiry without a listing to the client registering branch', function () {
    $client = clientFor($this->workspace);
    $branch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
    ]);
    $client->forceFill(['branch_id' => $branch->id])->save();

    $inquiry = $this->lifecycle->create($this->workspace, [
        'clientProfile' => $client,
        'source' => 'portal',
        'subject' => 'General question',
    ], $this->staff);

    expect($inquiry->branch_id)->toBe($branch->id);
});

// ── Status walk + history ───────────────────────────────────────────────────

it('walks new → assigned → in_progress with actor and history rows', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'walk_in',
        'contactName' => 'Mariyam Shazna',
        'contactPhone' => '+960 777-999888',
    ], $this->staff);

    $this->lifecycle->assign($inquiry, $this->staff, $this->staff);
    expect($inquiry->refresh()->status)->toBe(InquiryStatus::Assigned)
        ->and($inquiry->assigned_to_user_id)->toBe($this->staff->id);

    $this->lifecycle->beginProgress($inquiry, $this->staff);
    expect($inquiry->refresh()->status)->toBe(InquiryStatus::InProgress);

    $walk = InquiryStatusHistory::query()
        ->where('inquiry_id', $inquiry->id)
        ->orderBy('id')
        ->get();

    expect($walk->pluck('old_status')->all())->toBe([null, 'new', 'assigned'])
        ->and($walk->pluck('new_status')->all())->toBe(['new', 'assigned', 'in_progress'])
        ->and($walk->pluck('changed_by_user_id')->all())->toBe([$this->staff->id, $this->staff->id, $this->staff->id]);
});

it('marks an inquiry converted when it produces an application or viewing', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'portal',
        'clientProfile' => clientFor($this->workspace),
        'subject' => 'Portal lead',
    ], $this->staff);

    $this->lifecycle->assign($inquiry, $this->staff, $this->staff);
    $this->lifecycle->convert($inquiry, $this->staff, 'Produced a rental application');

    expect($inquiry->refresh()->status)->toBe(InquiryStatus::Converted);

    // converted is terminal.
    expect(fn () => $this->lifecycle->close($inquiry, $this->staff, 'Double close'))
        ->toThrow(InvalidInquiryTransition::class);
});

it('closes an inquiry with a mandatory reason', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'phone',
        'contactName' => 'Unreachable lead',
        'contactPhone' => '+960 700-222333',
    ], $this->staff);

    expect(fn () => $this->lifecycle->close($inquiry, $this->staff, '   '))
        ->toThrow(ValidationException::class);

    $this->lifecycle->close($inquiry, $this->staff, 'Client unreachable after three call attempts');
    expect($inquiry->refresh()->status)->toBe(InquiryStatus::Closed)
        ->and(InquiryStatusHistory::query()->where('inquiry_id', $inquiry->id)->latest('id')->value('reason'))
        ->toBe('Client unreachable after three call attempts');
});

it('refuses illegal inquiry transitions loudly before any mutation', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'walk_in',
        'contactName' => 'Early bird',
        'contactPhone' => '+960 700-333444',
    ], $this->staff);

    // new → in_progress is LEGAL (a portal lead can be worked directly);
    // the refusal comes after the terminal states.
    $this->lifecycle->beginProgress($inquiry, $this->staff);
    expect($inquiry->refresh()->status)->toBe(InquiryStatus::InProgress);

    // A portal lead converts straight into an application (legal from
    // in_progress); but any transition FROM converted is refused.
    $this->lifecycle->convert($inquiry, $this->staff, 'Straight to application');
    expect(fn () => $this->lifecycle->beginProgress($inquiry, $this->staff))
        ->toThrow(InvalidInquiryTransition::class)
        ->and($inquiry->refresh()->status)->toBe(InquiryStatus::Converted);
});

// ── Workspace safety ────────────────────────────────────────────────────────

it('is workspace-scoped like every business row', function () {
    $other = Workspace::factory()->create();
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'walk_in',
        'contactName' => 'Local lead',
        'contactPhone' => '+960 700-444555',
    ], $this->staff);

    expect(ClientInquiry::query()->get())->toHaveCount(1)
        ->and(ClientInquiry::query()->whereKey($inquiry->id)->exists())->toBeTrue()
        // The foreign workspace's row is invisible under our scope.
        ->and(ClientInquiry::query()->where('workspace_id', $other->id)->exists())->toBeFalse();

});

it('physically refuses cross-workspace child and parent references', function () {
    $other = Workspace::factory()->create();
    $listing = publishedListingFor($this->workspace);

    // A history row pointing at another workspace's inquiry is impossible
    // (composite child FK onto the anchor).
    expect(fn () => DB::table('inquiry_status_history')->insert([
        'workspace_id' => $other->id,
        'inquiry_id' => 1, // nothing at this anchor in the other workspace
        'new_status' => 'new',
        'created_at' => now(),
    ]))->toThrow(QueryException::class);

    // Raw insert of a foreign (workspace, inquiry) pair — the composite FK
    // needs the pair to exist in the anchor of THAT workspace.
    $inquiry = ClientInquiry::query()->withoutGlobalScope('workspace')->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => Branch::factory()->create(['workspace_id' => $this->workspace->id])->id,
        'inquiry_reference' => 'INQ-XX-00001',
        'source' => 'walk_in',
        'contact_name' => 'Anchor probe',
        'contact_phone' => '+960 700-555666',
        'status' => 'new',
    ]);

    expect(fn () => DB::table('inquiry_status_history')->insert([
        'workspace_id' => $other->id,
        'inquiry_id' => $inquiry->id,
        'new_status' => 'assigned',
        'created_at' => now(),
    ]))->toThrow(QueryException::class);

    // A portal inquiry referencing a foreign workspace's listing is
    // impossible: the composite FK (workspace_id, listing_id) rejects the pair.
    $foreignListing = PropertyListing::factory()
        ->inWorkspace($other)
        ->published()
        ->createOne();

    expect(fn () => DB::table('client_inquiries')->insert([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $listing->branch_id,
        'listing_id' => $foreignListing->id,
        'inquiry_reference' => 'INQ-XX-00002',
        'source' => 'portal',
        'status' => 'new',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('records system history rows without an actor', function () {
    $inquiry = $this->lifecycle->create($this->workspace, [
        'source' => 'web',
        'contactName' => 'Portal visitor',
        'contactEmail' => 'visitor@example.test',
    ], null);

    $row = InquiryStatusHistory::query()->where('inquiry_id', $inquiry->id)->sole();
    expect($row->changed_by_user_id)->toBeNull()
        ->and($row->updated_at)->toBeNull();
});
