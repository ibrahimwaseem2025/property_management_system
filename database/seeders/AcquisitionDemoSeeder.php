<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Enums\MatchRunTrigger;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\MatchRun;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Acquisition\Services\InquiryLifecycle;
use App\Domains\Acquisition\Services\MatchmakerService;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Services\ListingLifecycle;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * AcquisitionDemoSeeder — the Phase R4 slice of the integrated development
 * dataset (IMPLEMENTATION-ROADMAP §R4/§5): the discovery story over the
 * listings foundation.
 *
 *   portal inquiry:  client-1 asks about the Malé offer → the lifecycle
 *                    walks it to `converted` when the application lands
 *   walk-in inquiry: an anonymous front-desk lead, still `new`
 *   match run:       one run for client-1 over the searchable offers —
 *                    TWO matches, so the seeder first publishes a second
 *                    offer (Lotus Court unit B-1) through the REAL
 *                    ListingLifecycle (the dataset story grows per phase)
 *   application:     client-1's application on the Malé offer, UNDER REVIEW
 *
 * Every walk goes through the real services (gates + history). Idempotent:
 * guarded by the natural keys + status-driven advances. Prerequisites:
 * Workspace / Role / Geography / Branch / Coverage / PropertyType /
 * ProfileDemo / PropertyDemo / ListingDemo seeders.
 */
class AcquisitionDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping AcquisitionDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        $specialist = User::query()->where('email', 'specialist@example.test')->first();
        $receptionist = User::query()->where('email', 'receptionist@example.test')->first();

        if ($specialist === null || $receptionist === null) {
            $this->command->warn('Staff users missing; skipping AcquisitionDemoSeeder. Run ProfileDemoSeeder first.');

            return;
        }

        $inquiryLifecycle = app(InquiryLifecycle::class);
        $applicationLifecycle = app(ApplicationLifecycle::class);
        $matchmaker = app(MatchmakerService::class);

        $maleListing = PropertyListing::query()
            ->where('workspace_id', $workspace->id)
            ->where('listing_reference', 'like', 'LST-ML-%')
            ->first();

        if ($maleListing === null) {
            $this->command->warn('Malé listing missing; skipping AcquisitionDemoSeeder. Run ListingDemoSeeder first.');

            return;
        }

        // ── 1. PORTAL INQUIRY (client-1 → converted) ────────────────────
        $client1 = ClientProfile::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('user', fn ($q) => $q->where('email', 'client-1@example.test'))
            ->first();

        if ($client1 === null) {
            $this->command->warn('client-1 profile missing; skipping AcquisitionDemoSeeder.');

            return;
        }

        $portalInquiry = $this->firstOrLogInquiry($inquiryLifecycle, $workspace, [
            'clientProfile' => $client1,
            'listing' => $maleListing,
            'source' => 'portal',
            'subject' => 'Interested in the sea-facing 2BR flat',
            'message' => 'Saw the listing on the portal — is it still available from next month?',
        ], $receptionist, 'INQ-ML-P');

        // ── 2. WALK-IN INQUIRY (anonymous, still new) ───────────────────
        $this->firstOrLogInquiry($inquiryLifecycle, $workspace, [
            'branch' => $maleListing->branch,
            'source' => 'walk_in',
            'contactName' => 'Aishath Manika',
            'contactPhone' => '+960 777-123456',
            'subject' => 'Walk-in: looking for a 1BR studio',
            'message' => 'Walked in asking about budget studios near the market.',
        ], $receptionist, 'INQ-ML-W');

        // ── 3. A SECOND SEARCHABLE OFFER (Lotus Court unit B-1) ─────────
        // The match run needs two live candidates; ListingDemoSeeder left
        // the building's other units unadvertised.
        $secondListing = $this->publishSecondOffer($workspace);

        // ── 4. MATCH RUN for client-1 (two matches) ─────────────────────
        $run = MatchRun::query()->where('workspace_id', $workspace->id)->first();

        if ($run === null) {
            try {
                $run = $matchmaker->run($client1, MatchRunTrigger::Manual, $specialist);
            } catch (\Throwable $exception) {
                $this->command->warn("Match run skipped: {$exception->getMessage()}");
            }
        }

        // ── 5. APPLICATION under review (client-1 on the Malé offer) ────
        $application = RentalApplication::query()
            ->where('workspace_id', $workspace->id)
            ->where('listing_id', $maleListing->id)
            ->where('client_profile_id', $client1->id)
            ->first();

        if ($application === null) {
            try {
                $application = $applicationLifecycle->submit($maleListing, $client1, [
                    'source' => 'client_portal',
                    'requestedStartDate' => now()->addDays(10)->toDateString(),
                    'requestedDurationMonths' => 12,
                    'message' => 'Non-smoking household, stable employment, looking for a long-term home.',
                    'assignedTo' => $specialist,
                    'inquiry' => $portalInquiry,
                ]);
            } catch (\Throwable $exception) {
                $this->command->warn("Application submit skipped: {$exception->getMessage()}");

                return;
            }
        }

        if ($application->status === ApplicationStatus::Submitted) {
            $applicationLifecycle->beginReview($application, $specialist);
        }

        // Housekeeping: keep the acquisition counters aligned with reality
        // (gaps acceptable — the counter is never decremented).
        $this->alignSequence($workspace, SequenceType::Inquiry, ClientInquiry::query()->where('workspace_id', $workspace->id)->count());
        $this->alignSequence($workspace, SequenceType::Application, RentalApplication::query()->where('workspace_id', $workspace->id)->count());
    }

    /**
     * firstOrCreate by natural key (subject + source + workspace), walking
     * the real lifecycle only when a row is freshly created.
     */
    private function firstOrLogInquiry(
        InquiryLifecycle $lifecycle,
        Workspace $workspace,
        array $data,
        ?User $receptionist,
        string $tag,
    ): ClientInquiry {
        $subject = $data['subject'] ?? '';

        $existing = ClientInquiry::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject', $subject)
            ->first();

        if ($existing instanceof ClientInquiry) {
            return $existing;
        }

        try {
            $inquiry = $lifecycle->create($workspace, $data, $receptionist);

            // The walk-in stays in the queue (new); the portal lead walks to
            // assigned → in_progress while the desk picks it up.
            if ($data['source'] === 'portal') {
                $handler = $data['assignedTo'] ?? $receptionist;
                if ($handler !== null && $inquiry->status === InquiryStatus::New) {
                    $lifecycle->assign($inquiry, $handler, $receptionist);
                    $lifecycle->beginProgress($inquiry, $receptionist);
                }
            }

            return $inquiry;
        } catch (\Throwable $exception) {
            $this->command->warn("AcquisitionDemoSeeder: inquiry {$tag} skipped: {$exception->getMessage()}");

            /** @var ClientInquiry $probe */
            $probe = ClientInquiry::query()
                ->where('workspace_id', $workspace->id)
                ->where('subject', $subject)
                ->firstOrNew();

            return $probe;
        }
    }

    /**
     * Publish a second offer (Lotus Court B-1) through the REAL lifecycle
     * so the match run has two searchable candidates.
     */
    private function publishSecondOffer(Workspace $workspace): ?PropertyListing
    {
        $building = Property::query()
            ->where('workspace_id', $workspace->id)
            ->where('name', 'Lotus Court')
            ->first();

        if ($building === null) {
            return null;
        }

        $unit = PropertyUnit::query()
            ->where('workspace_id', $workspace->id)
            ->where('property_id', $building->id)
            ->where('unit_code', 'B-1')
            ->first();

        if ($unit === null) {
            return null;
        }

        // A deterministic candidate for the demo match run: client-1's band.
        if ((int) $unit->bedrooms !== 2) {
            $unit->forceFill(['bedrooms' => 2])->save();
        }

        $existing = PropertyListing::query()
            ->where('workspace_id', $workspace->id)
            ->where('property_unit_id', $unit->id)
            ->first();

        if ($existing instanceof PropertyListing) {
            return $existing;
        }

        $manager = User::query()->where('email', 'manager@example.test')->first()
            ?? User::query()->whereHas('roles', fn ($q) => $q->where('name', 'Branch Manager'))->first();
        $ownerProfile = $building->ownerships()->orderBy('valid_from')->first()?->ownerProfile;

        if ($manager === null || $ownerProfile === null) {
            return null;
        }

        try {
            $lifecycle = app(ListingLifecycle::class);
            $allocated = $lifecycle->allocateReference($workspace, $building->branch);

            $listing = PropertyListing::create([
                'workspace_id' => $workspace->id,
                'property_id' => $building->id,
                'property_unit_id' => $unit->id,
                'owner_profile_id' => $ownerProfile->id,
                'branch_id' => $building->branch_id,
                'listing_reference' => $allocated->reference,
                'title' => '2-bedroom apartment in Lotus Court, Hulhumalé (unit B-1)',
                'description' => 'Second-floor unfurnished unit in the three-unit building; service charge included.',
                'monthly_rent' => '16500.00',
                'currency_code' => 'MVR',
                'minimum_lease_months' => 12,
                'available_from' => now()->toDateString(),
                'created_by_user_id' => $manager->id,
            ])->refresh();

            $lifecycle->publish($listing, $manager);

            return $listing;
        } catch (\Throwable $exception) {
            $this->command->warn("AcquisitionDemoSeeder: second offer skipped: {$exception->getMessage()}");

            return null;
        }
    }

    private function alignSequence(Workspace $workspace, SequenceType $type, int $count): void
    {
        if ($count <= 0) {
            return;
        }

        $sequence = WorkspaceSequence::query()
            ->withoutGlobalScope('workspace')
            ->firstOrCreate(
                ['workspace_id' => $workspace->id, 'sequence_type' => $type->value],
                ['prefix' => 'INQ-ML-', 'current_value' => 0],
            );
        if ($sequence->current_value < $count) {
            $sequence->forceFill(['current_value' => $count])->save();
        }
    }
}
