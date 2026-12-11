<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Profiles\Services\PreferenceBackfill;
use App\Domains\Profiles\Services\ProfileLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceMembership;
use Faker\Factory as Faker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

/**
 * ProfileDemoSeeder — the Phase R1 slice of the integrated development
 * dataset (IMPLEMENTATION-ROADMAP §5.2): the Housing_4_Raajje people and
 * their hardened profiles.
 *
 *   staff: Malé branch manager, property specialist (Malé + Hulhumalé),
 *          receptionist (Malé) — attached to their branches
 *   owner A: fully verified, encrypted payout details, national ID in the
 *            registry — AND deliberately also a client profile sharing the
 *            SAME identity row (the approved dual-role case)
 *   owner B: pending (stays unverified in R1; suspension lands with the
 *            dataset's later phases)
 *   clients 1–3: preferences per the roadmap (Henveiru 1–2 BR ≤ 25k;
 *            Hulhumalé furnished 2–3 BR; Villingili budget studio)
 *
 * Synthetic identity numbers ONLY, always generated through the production
 * IdentityVault (same normalise → encrypt → blind-hash path as live data).
 * Idempotent (firstOrCreate everywhere) and prerequisite-guarded: run after
 * Workspace / Role / Geography / Branch seeders.
 */
class ProfileDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping ProfileDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        $vault = app(IdentityVault::class);
        $lifecycle = app(ProfileLifecycle::class);
        $admin = app(PermissionRegistrar::class);
        $faker = Faker::create(config('app.faker_locale', 'en_US'));
        $password = Hash::make('password');

        $branches = Branch::query()
            ->where('workspace_id', $workspace->id)
            ->get()
            ->keyBy(fn (Branch $branch): string => $branch->slug);

        // ── Staff ────────────────────────────────────────────────────────
        $manager = $this->firstOrCreateUser($faker, 'Hassan', 'Shakeeb', 'manager', $password);
        WorkspaceMembership::attach($manager, $workspace, 'Branch Manager');
        $male = $branches->get('male');
        if ($male instanceof Branch) {
            $male->users()->syncWithoutDetaching([$manager->id]);
        }

        $specialist = $this->firstOrCreateUser($faker, 'Aishath', 'Nadha', 'specialist', $password);
        WorkspaceMembership::attach($specialist, $workspace, 'Staff');
        foreach (['male', 'hulhumale'] as $slug) {
            $branch = $branches->get($slug);
            if ($branch instanceof Branch) {
                $branch->users()->syncWithoutDetaching([$specialist->id]);
            }
        }

        $receptionist = $this->firstOrCreateUser($faker, 'Mariyam', 'Looba', 'receptionist', $password);
        WorkspaceMembership::attach($receptionist, $workspace, 'Receptionist');
        if ($male instanceof Branch) {
            $male->users()->syncWithoutDetaching([$receptionist->id]);
        }

        // A workspace Admin for the demo flows that need it.
        $adminUser = $this->firstOrCreateUser($faker, 'Aishath', 'Riza', 'workspace-admin', $password);
        WorkspaceMembership::attach($adminUser, $workspace, 'Admin');

        // ── Owner A — verified, bank details, registry identity, dual-role ──
        $ownerA = $this->firstOrCreateUser($faker, 'Ibrahim', 'Wajeeh', 'owner-a', $password);
        WorkspaceMembership::attach($ownerA, $workspace, 'Owner');

        $ownerAProfile = OwnerProfile::firstOrCreate(
            ['workspace_id' => $workspace->id, 'user_id' => $ownerA->id],
            [
                'status' => 'pending',
                'phone' => '+960 777-000111',
                'alt_phone' => null,
                'address' => 'Hithaffahi Magu, Malé',
                'island' => 'Malé',
                'payout_method' => 'bank_transfer',
                'bank_name' => 'Bank of Maldives',
                'bank_account_holder' => $ownerA->fullName(),
                'bank_account_number' => '7700001111', // encrypted cast at rest
                'payout_notes' => 'Payouts after the 5th of each month.',
            ],
        );

        // Owner A's identity — synthetic national ID through the vault.
        $identityA = $vault->findOrCreate(
            $workspace->id,
            'national_id',
            'A0000001',
            ['expires_at' => '2032-06-30'],
            $adminUser->id,
        );
        if ($ownerAProfile->identity_registry_id !== $identityA->id) {
            $ownerAProfile->linkIdentity($identityA);
        }

        if ($ownerAProfile->status->value !== 'active') {
            $lifecycle->verifyOwner($ownerAProfile, $adminUser);
        }

        // Owner A deliberately also holds a client profile — the approved
        // dual-role case: the SAME person, the SAME identity registry row.
        $clientAProfile = ClientProfile::firstOrCreate(
            ['workspace_id' => $workspace->id, 'user_id' => $ownerA->id],
            [
                'status' => 'pending',
                'phone' => '+960 777-000111',
                'nationality' => 'Maldivian',
                'household_size' => 3,
                'preferred_islands' => 'Malé',
                'min_bedrooms' => 2,
                'max_bedrooms' => 3,
                'furnished' => 'any',
                'max_rent_budget' => 30000,
                'currency' => 'MVR',
            ],
        );
        if ($clientAProfile->identity_registry_id !== $identityA->id) {
            $clientAProfile->linkIdentity($identityA);
        }

        // ── Owner B — pending, stays unverified in this phase ───────────
        $ownerB = $this->firstOrCreateUser($faker, 'Adam', 'Naseem', 'owner-b', $password);
        WorkspaceMembership::attach($ownerB, $workspace, 'Owner');

        $ownerBProfile = OwnerProfile::firstOrCreate(
            ['workspace_id' => $workspace->id, 'user_id' => $ownerB->id],
            [
                'status' => 'pending',
                'phone' => '+960 777-000222',
                'island' => 'Hulhumalé',
                'address' => 'Hulhumalé Phase 1',
                'payout_method' => 'cash',
            ],
        );

        $identityB = $vault->findOrCreate(
            $workspace->id,
            'passport',
            'P0000002',
            ['expires_at' => '2029-02-15'],
            $adminUser->id,
        );
        if ($ownerBProfile->identity_registry_id !== $identityB->id) {
            $ownerBProfile->linkIdentity($identityB);
        }

        // ── Clients 1–3 with their preferences ──────────────────────────
        $clients = [
            [
                'user' => ['Ahmed', 'Firaq', 'client-1', '+960 700-111111'],
                'profile' => [
                    'nationality' => 'Maldivian', 'household_size' => 2,
                    'preferred_islands' => 'Malé', 'min_bedrooms' => 1, 'max_bedrooms' => 2,
                    'furnished' => 'unfurnished', 'max_rent_budget' => 25000,
                ],
                'islands' => ['Malé'],
                'localAreas' => ['Henveiru'],
                'budget' => [15000, 25000],
            ],
            [
                'user' => ['Fathimath', 'Zuhaira', 'client-2', '+960 700-222222'],
                'profile' => [
                    'nationality' => 'Maldivian', 'household_size' => 4,
                    'preferred_islands' => 'Hulhumalé', 'min_bedrooms' => 2, 'max_bedrooms' => 3,
                    'furnished' => 'furnished', 'max_rent_budget' => 28000,
                ],
                'islands' => ['Hulhumalé'],
                'localAreas' => ['Hulhumalé Phase 1', 'Hulhumalé Phase 2'],
                'budget' => [20000, 28000],
            ],
            [
                'user' => ['Moosa', 'Rifau', 'client-3', '+960 700-333333'],
                'profile' => [
                    'nationality' => 'Maldivian', 'household_size' => 1,
                    'preferred_islands' => 'Villingili', 'min_bedrooms' => 1, 'max_bedrooms' => 1,
                    'furnished' => 'any', 'max_rent_budget' => 9000,
                ],
                'islands' => ['Villingili'],
                'localAreas' => [],
                'budget' => [6000, 9000],
            ],
        ];

        foreach ($clients as $index => $client) {
            [$first, $last, $slug, $phone] = $client['user'];

            $user = $this->firstOrCreateUser($faker, $first, $last, $slug, $password);
            WorkspaceMembership::attach($user, $workspace, 'Client');

            $profile = ClientProfile::firstOrCreate(
                ['workspace_id' => $workspace->id, 'user_id' => $user->id],
                array_merge([
                    'status' => 'pending',
                    'phone' => $phone,
                    'currency' => 'MVR',
                ], $client['profile']),
            );

            // Verify a couple of clients so matching/applications (later
            // phases) have active accounts to work with.
            if ($index < 2 && $profile->status->value !== 'active') {
                $lifecycle->verifyClient($profile, $adminUser);
            }

            // Structured default preference row (legacy snapshot columns).
            ClientPreference::firstOrCreate(
                ['client_profile_id' => $profile->id, 'is_default' => true],
                [
                    'workspace_id' => $workspace->id,
                    'preference_name' => null,
                    'min_bedrooms' => $client['profile']['min_bedrooms'],
                    'max_bedrooms' => $client['profile']['max_bedrooms'],
                    'min_budget' => $client['budget'][0],
                    'max_budget' => $client['budget'][1],
                    'currency' => 'MVR',
                    'furnished_preference' => $client['profile']['furnished'],
                ],
            );

            foreach ($client['islands'] as $islandName) {
                $island = Island::query()->where('name', $islandName)->first();
                if ($island !== null) {
                    $profile->preferredIslands()->syncWithoutDetaching([$island->id]);
                }
            }

            foreach ($client['localAreas'] as $areaName) {
                $area = LocalArea::query()->where('name', $areaName)->first();
                if ($area !== null) {
                    $profile->preferredLocalAreas()->syncWithoutDetaching([$area->id]);
                }
            }
        }

        // Housekeeping: anyone (in this workspace) still missing a default
        // preference row gets one from the snapshot columns — same contract
        // as the data migration.
        app(PreferenceBackfill::class)->run();

        // Registrator resets the team context so later seeders aren't
        // accidentally scoped.
        $admin->setPermissionsTeamId(null);

        if (app()->environment('local', 'staging')) {
            Log::info('ProfileDemoSeeder: demo people + identities seeded.', [
                'workspace' => $workspace->slug,
                'registry_rows' => IdentityRegistry::query()->count(),
            ]);
        }
    }

    /**
     * firstOrCreate a deterministic demo user by email slug.
     */
    private function firstOrCreateUser($faker, string $first, string $last, string $slug, string $password): User
    {
        return User::firstOrCreate(
            ['email' => "{$slug}@example.test"],
            [
                'first_name' => $first,
                'last_name' => $last,
                'password' => $password,
                'email_verified_at' => now(),
            ],
        );
    }
}
