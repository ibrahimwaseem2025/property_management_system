<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Enums\ViewingStatus;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use App\Domains\Viewings\Services\ViewingLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * ViewingDemoSeeder — the Phase R5 slice of the integrated development
 * dataset (IMPLEMENTATION-ROADMAP §R5/§5):
 *
 *   completed viewing: on the Malé offer, escorted by the specialist, with
 *                      the full feedback record (interested + PRICE_HIGH +
 *                      owner_summary; the raw comment stays staff-only)
 *   scheduled viewing: one upcoming appointment on the same offer
 *
 * Both walks go through the real ViewingLifecycle (gates + history).
 * Prerequisites: the foundation stack through AcquisitionDemoSeeder (the
 * clients ride the acquisition slice).
 */
class ViewingDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping ViewingDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        $lifecycle = app(ViewingLifecycle::class);

        $maleListing = PropertyListing::query()
            ->where('workspace_id', $workspace->id)
            ->where('listing_reference', 'like', 'LST-ML-%')
            ->first();

        if ($maleListing === null) {
            $this->command->warn('Malé listing missing; skipping ViewingDemoSeeder. Run ListingDemoSeeder first.');

            return;
        }

        $specialist = User::query()->where('email', 'specialist@example.test')->first();
        $manager = User::query()->where('email', 'manager@example.test')->first();

        if ($specialist === null || $manager === null) {
            $this->command->warn('Staff users missing; skipping ViewingDemoSeeder. Run ProfileDemoSeeder first.');

            return;
        }

        $client1 = ClientProfile::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('user', fn ($q) => $q->where('email', 'client-1@example.test'))
            ->first();

        if ($client1 === null) {
            $this->command->warn('client-1 profile missing; skipping ViewingDemoSeeder.');

            return;
        }

        // ── 1. COMPLETED viewing with structured feedback ────────────────
        $completed = Viewing::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', ViewingStatus::Completed->value)
            ->first();

        if ($completed === null) {
            try {
                // BR-41 demands future scheduling — so the completed walk
                // happens "3 days ago" on a shifted test clock (the lifecycle
                // stays real; the dataset stays coherent).
                Carbon::setTestNow(now()->subDays(3)->setHour(15)->setMinutes(0)->setSeconds(0));
                $completed = $lifecycle->schedule(
                    $maleListing,
                    $client1,
                    now()->addHours(2),
                    $specialist,
                    $specialist,
                    notes: 'Client arrived on time; visited both rooms and the rooftop tank area.',
                );

                $lifecycle->complete($completed, $specialist, now()->addMinutes(50), [
                    'interested' => true,
                    'sentiment' => 'positive',
                    // STAFF-ONLY verbatim words — never owner-facing.
                    'comments' => 'Asked about parking availability and the water tank schedule; wants to measure rooms for furniture.',
                    // The anonymised owner-facing summary.
                    'ownerSummary' => 'Prospective tenant responded well; strong interest, discussed move-in timing.',
                ]);

                $priceHigh = ViewingFeedbackCategory::query()->where('code', 'PRICE_HIGH')->first();
                if ($priceHigh !== null) {
                    $completed->feedback->categories()->syncWithoutDetaching([$priceHigh->id]);
                }
            } catch (\Throwable $exception) {
                $this->command->warn("ViewingDemoSeeder: completed viewing skipped: {$exception->getMessage()}");
            } finally {
                Carbon::setTestNow();
            }
        }

        // ── 2. SCHEDULED upcoming viewing ────────────────────────────────
        $scheduledExists = Viewing::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [ViewingStatus::Scheduled->value, ViewingStatus::Confirmed->value, ViewingStatus::Rescheduled->value])
            ->exists();

        if (! $scheduledExists) {
            $client2 = ClientProfile::query()
                ->where('workspace_id', $workspace->id)
                ->whereHas('user', fn ($q) => $q->where('email', 'client-2@example.test'))
                ->first();

            if ($client2 !== null) {
                try {
                    $lifecycle->schedule(
                        $maleListing,
                        $client2,
                        now()->addDays(2)->setHour(10)->setMinutes(30)->setSeconds(0),
                        $specialist,
                        $specialist,
                        notes: 'Second visitor for the weekend slot; client bringing an electrician friend.',
                    );
                } catch (\Throwable $exception) {
                    $this->command->warn("ViewingDemoSeeder: scheduled viewing skipped: {$exception->getMessage()}");
                }
            }
        }

        // Keep the viewing counter aligned with reality (gaps acceptable).
        $viewingCount = Viewing::query()->withoutGlobalScope('workspace')->where('workspace_id', $workspace->id)->count();
        if ($viewingCount > 0) {
            $sequence = WorkspaceSequence::query()
                ->withoutGlobalScope('workspace')
                ->firstOrCreate(
                    ['workspace_id' => $workspace->id, 'sequence_type' => SequenceType::Viewing->value],
                    ['prefix' => 'VW-ML-', 'current_value' => 0],
                );
            if ($sequence->current_value < $viewingCount) {
                $sequence->forceFill(['current_value' => $viewingCount])->save();
            }
        }
    }
}
