<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\RegistrationStatus;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Enums\UnitOperationalStatus;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Property\Models\PropertyMedia;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Property\Services\PropertyLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Faker\Factory as Faker;
use Illuminate\Database\Seeder;

/**
 * PropertyDemoSeeder — the Phase R2 slice of the integrated development
 * dataset (IMPLEMENTATION-ROADMAP §R2): the property foundation over the
 * existing people (ProfileDemoSeeder's owner A is the active submitter).
 *
 *   registrations: one draft, one submitted (Malé), one approved (Malé
 *                  single-unit apartment — the full conversion walk), one
 *                  approved (Hulhumalé building whose SECOND and THIRD
 *                  units are added post-approval to make the 3-unit shape)
 *   co-ownership:  owner B joins the Malé apartment at 40 % (owner A keeps
 *                  60 %) — the dated multi-owner case
 *   agreement:     one percentage mandate (7.5 %) on the Malé apartment
 *   media:         gallery metadata rows over existing file_items-free rows
 *                  (caption/order/primary only; files ride the file system)
 *
 * Every row respects workspace/branch boundaries, lifecycle rules (all
 * conversions through PropertyLifecycle) and the reference-allocation
 * scheme. Idempotent: guarded by deterministic registration codes/keys.
 * Prerequisites: Workspace / Role / Geography / Branch / Coverage /
 * PropertyType / ProfileDemo seeders.
 */
class PropertyDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping PropertyDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        $faker = Faker::create(config('app.faker_locale', 'en_US'));

        $branches = Branch::query()
            ->where('workspace_id', $workspace->id)
            ->get()
            ->keyBy(fn (Branch $branch): string => $branch->slug);

        $islands = Island::query()->whereIn('name', ['Malé', 'Hulhumalé'])->get()->keyBy('name');
        $male = $islands->get('Malé');
        $hulhumale = $islands->get('Hulhumalé');

        $types = PropertyType::query()->get()->keyBy('code');
        $apartment = $types->get('apartment');

        if ($male === null || $hulhumale === null || $apartment === null) {
            $this->command->warn('Geography (Malé/Hulhumalé) or property types missing; skipping PropertyDemoSeeder.');

            return;
        }

        // The active submitter: ProfileDemoSeeder's owner A (verified).
        $ownerAProfile = OwnerProfile::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();
        if ($ownerAProfile === null) {
            $this->command->warn('No active owner profile found; skipping PropertyDemoSeeder. Run ProfileDemoSeeder first.');

            return;
        }

        // Owner B (pending per the R1 dataset contract D7) joins as the
        // 40 % co-owner. A pending PROFILE does not invalidate a recorded
        // deed: the ownership row carries its own verification_status axis
        // (unverified here — the deed is real, profile verification is a
        // separate workflow). BR-14 gates submissions, not ownership history.
        $ownerBProfile = OwnerProfile::query()
            ->withTrashed()
            ->where('workspace_id', $workspace->id)
            ->whereNull('deleted_at')
            ->whereKeyNot($ownerAProfile->id)
            ->orderBy('id')
            ->first();

        // The staff actors: the branch manager verifies, the owner submits.
        $manager = User::query()->where('email', 'manager@example.test')->first()
            ?? User::query()->whereHas('roles', fn ($q) => $q->where('name', 'Branch Manager'))->first();
        $submitter = $ownerAProfile->user;
        if ($manager === null || $submitter === null) {
            $this->command->warn('Manager or owner user missing; skipping PropertyDemoSeeder.');

            return;
        }

        $lifecycle = app(PropertyLifecycle::class);

        // ── 1. Draft registration (owner keeps a half-filled form) ──────
        PropertyRegistration::firstOrCreate(
            [
                'workspace_id' => $workspace->id,
                'owner_profile_id' => $ownerAProfile->id,
                'proposed_name' => 'Villa Sanddrift',
            ],
            [
                'property_type_id' => $apartment->id,
                'island_id' => $male->id,
                'house_name' => 'Sanddrift',
                'goalhi' => 'Boduthakurufaanu Magu',
                'room_count' => 4,
                'bathroom_count' => 2,
                'furnished_status' => 'semi_furnished',
                'target_monthly_rent' => '28000.00',
                'currency_code' => 'MVR',
                'owner_verified_phone' => $ownerAProfile->phone,
                'status' => 'draft',
            ],
        );

        // ── 2. Submitted registration on Hulhumalé (BR-20 derives branch) ─
        $submitted = PropertyRegistration::firstOrCreate(
            [
                'workspace_id' => $workspace->id,
                'owner_profile_id' => $ownerAProfile->id,
                'proposed_name' => 'Kamadhoo Residence',
            ],
            [
                'property_type_id' => $apartment->id,
                'branch_id' => $branches->get('hulhumale')?->id,
                'island_id' => $hulhumale->id,
                'house_name' => 'Kamadhoo',
                'goalhi' => 'Hulhumalé Magu',
                'room_count' => 3,
                'bathroom_count' => 2,
                'furnished_status' => 'furnished',
                'target_monthly_rent' => '22000.00',
                'currency_code' => 'MVR',
                'owner_verified_phone' => $ownerAProfile->phone,
                'status' => 'draft',
            ],
        );
        $this->advance($lifecycle, $submitted, $submitter, $manager, ['submit']);

        // ── 3. APPROVED: the single-unit Malé apartment (full walk) ─────
        $apartmentRegistration = PropertyRegistration::firstOrCreate(
            [
                'workspace_id' => $workspace->id,
                'owner_profile_id' => $ownerAProfile->id,
                'proposed_name' => 'Reef View Flat',
            ],
            [
                'property_type_id' => $apartment->id,
                'island_id' => $male->id,
                'house_name' => 'Gulhifannu Lodge',
                'goalhi' => 'Nirufenmagu',
                'address_details' => 'Second floor, sea-facing side',
                'room_count' => 2,
                'bathroom_count' => 1.5,
                'furnished_status' => 'semi_furnished',
                'target_monthly_rent' => '12500.00',
                'currency_code' => 'MVR',
                'owner_verified_phone' => $ownerAProfile->phone,
                'status' => 'draft',
            ],
        );
        $this->advance($lifecycle, $apartmentRegistration, $submitter, $manager, ['submit', 'review', 'approve']);
        $maleApartment = $apartmentRegistration->approvedProperty()->first();

        // ── 4. APPROVED: the Hulhumalé building → 3 units ────────────────
        $buildingRegistration = PropertyRegistration::firstOrCreate(
            [
                'workspace_id' => $workspace->id,
                'owner_profile_id' => $ownerAProfile->id,
                'proposed_name' => 'Lotus Court',
            ],
            [
                'property_type_id' => $apartment->id,
                'island_id' => $hulhumale->id,
                'house_name' => 'Lotus Court',
                'goalhi' => 'Nirolhu Magu',
                'room_count' => 2,
                'bathroom_count' => 1,
                'furnished_status' => 'unfurnished',
                'target_monthly_rent' => '15000.00',
                'currency_code' => 'MVR',
                'owner_verified_phone' => $ownerAProfile->phone,
                'status' => 'draft',
            ],
        );
        $this->advance($lifecycle, $buildingRegistration, $submitter, $manager, ['submit', 'review', 'approve']);
        $building = $buildingRegistration->approvedProperty()->first();

        if ($building instanceof Property) {
            // The two extra units that make the 3-unit building shape (A-1
            // came from the approval transaction).
            PropertyUnit::firstOrCreate(
                ['workspace_id' => $workspace->id, 'property_id' => $building->id, 'unit_code' => 'A-2'],
                ['floor_number' => 1, 'bedrooms' => 2, 'bathrooms' => 1,
                    'area_sqm' => '72.50', 'furnished_status' => 'unfurnished',
                    'operational_status' => UnitOperationalStatus::Active->value],
            );
            PropertyUnit::firstOrCreate(
                ['workspace_id' => $workspace->id, 'property_id' => $building->id, 'unit_code' => 'B-1'],
                ['floor_number' => 2, 'bedrooms' => 3, 'bathrooms' => 2,
                    'area_sqm' => '95.00', 'furnished_status' => 'semi_furnished',
                    'operational_status' => UnitOperationalStatus::Active->value],
            );
        }

        // ── 5. The 60/40 co-ownership on the Malé apartment ─────────────
        if ($maleApartment instanceof Property && $ownerBProfile instanceof OwnerProfile) {
            PropertyOwnership::firstOrCreate(
                [
                    'workspace_id' => $workspace->id,
                    'property_id' => $maleApartment->id,
                    'owner_profile_id' => $ownerBProfile->id,
                ],
                [
                    'ownership_percentage' => '40.00',
                    'valid_from' => now()->subMonths(2)->toDateString(),
                    'ownership_reference' => 'DEED-2026-0401',
                    'verification_status' => 'unverified',
                    'recorded_by_user_id' => $manager->id,
                ],
            );

            // Owner A's 100 % initial share is closed out to the 60 % shape.
            $initial = PropertyOwnership::query()
                ->where('property_id', $maleApartment->id)
                ->where('owner_profile_id', $ownerAProfile->id)
                ->whereNull('valid_until')
                ->first();
            if ($initial instanceof PropertyOwnership) {
                $initial->forceFill([
                    'ownership_percentage' => '60.00',
                    'ownership_reference' => 'DEED-2026-0400',
                    'verification_status' => 'verified',
                ])->save();
            }
        }

        // ── 6. One percentage management agreement (U5: per-agreement rate) ─
        if ($maleApartment instanceof Property) {
            PropertyManagementAgreement::firstOrCreate(
                [
                    'workspace_id' => $workspace->id,
                    'property_id' => $maleApartment->id,
                    'agreement_reference' => 'AGR-2026-0001',
                ],
                [
                    'owner_profile_id' => $ownerAProfile->id,
                    'status' => 'active',
                    'effective_from' => now()->subMonth()->toDateString(),
                    'effective_until' => null,
                    'management_scope' => 'Rent collection, tenant communication, maintenance coordination',
                    'fee_type' => 'percentage',
                    'fee_value' => '7.50',
                    'signed_at' => now()->subMonth()->subDays(5),
                    'created_by_user_id' => $manager->id,
                ],
            );
        }

        // ── 7. Gallery metadata on the Malé apartment ───────────────────
        if ($maleApartment instanceof Property) {
            $galleries = [
                ['caption' => 'Street view', 'display_order' => 1, 'is_primary' => true],
                ['caption' => 'Living room', 'display_order' => 2, 'is_primary' => false],
                ['caption' => 'Balcony', 'display_order' => 3, 'is_primary' => false],
            ];
            foreach ($galleries as $row) {
                PropertyMedia::firstOrCreate(
                    [
                        'workspace_id' => $workspace->id,
                        'property_id' => $maleApartment->id,
                        'caption' => $row['caption'],
                    ],
                    [
                        'file_item_id' => null,
                        'display_order' => $row['display_order'],
                        'is_primary' => $row['is_primary'],
                    ],
                );
            }
        }

        // Keep the property counter aligned with reality even when the
        // dataset was partially seeded before (gaps acceptable).
        if (Property::query()->where('workspace_id', $workspace->id)->count() > 0) {
            $sequence = WorkspaceSequence::query()
                ->withoutGlobalScope('workspace')
                ->firstOrCreate(
                    ['workspace_id' => $workspace->id, 'sequence_type' => SequenceType::Property->value],
                    ['prefix' => 'H4R-ML-', 'current_value' => 0],
                );
            if ($sequence->current_value < Property::query()->where('workspace_id', $workspace->id)->count()) {
                $sequence->forceFill(['current_value' => Property::query()->where('workspace_id', $workspace->id)->count()])->save();
            }
        }
    }

    /**
     * Drive one registration through the ST-01 steps it has not reached yet
     * (idempotent: statuses decide the remaining walk).
     *
     * @param  array<int, string>  $steps
     */
    private function advance(PropertyLifecycle $lifecycle, PropertyRegistration $registration, User $submitter, User $manager, array $steps): void
    {
        foreach ($steps as $step) {
            try {
                match ($step) {
                    'submit' => $registration->fresh()->status === RegistrationStatus::Draft
                        ? $lifecycle->submit($registration, $submitter)
                        : null,
                    'review' => $registration->fresh()->status === RegistrationStatus::Submitted
                        ? $lifecycle->review($registration, $manager)
                        : null,
                    'approve' => $registration->fresh()->status === RegistrationStatus::UnderReview
                        ? $lifecycle->approve($registration, $manager)
                        : null,
                    default => null,
                };
            } catch (\Throwable $exception) {
                // A dataset must never break seeding: skip this walk when a
                // rule blocks it (e.g. the demo owner lost verification).
                $this->command->warn("PropertyDemoSeeder: {$step} skipped for registration {$registration->id}: {$exception->getMessage()}");

                return;
            }
        }
    }
}
