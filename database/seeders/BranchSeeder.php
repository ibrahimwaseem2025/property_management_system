<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Branches\Models\Branch;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * Phase 1 "Initial organisation data": the three Housing_4_Raajje branches,
 * seeded into the default workspace (WORKSPACES_DEFAULT_WORKSPACE) — the same
 * workspace WorkspaceSeeder guarantees to exist. Idempotent (firstOrCreate on
 * workspace_id + slug) so re-seeding never duplicates rows and never clobbers
 * manual edits.
 */
class BranchSeeder extends Seeder
{
    /**
     * The Housing_4_Raajje branch offices, in their canonical creation order.
     * Slugs are fixed (not name-derived) so locale changes never re-slug a
     * seeded branch.
     *
     * @var array<int, array{name: string, slug: string, address: string}>
     */
    private const BRANCHES = [
        ['name' => 'Malé Branch', 'slug' => 'male', 'address' => 'Malé, Maldives'],
        ['name' => 'Hulhumalé Branch', 'slug' => 'hulhumale', 'address' => 'Hulhumalé, Maldives'],
        ['name' => 'Villingili Branch', 'slug' => 'villingili', 'address' => 'Villingili (Villimalé), Maldives'],
    ];

    public function run(): void
    {
        $slug = (string) config('workspaces.default_workspace_slug', 'default');
        $workspace = Workspace::query()->where('slug', $slug)->first();

        if ($workspace === null) {
            // Same tolerance as UserSeeder: warn loudly instead of dying when
            // the default workspace isn't seeded yet.
            $this->command->warn("Workspace '{$slug}' not found; skipping BranchSeeder. Run WorkspaceSeeder first.");

            return;
        }

        foreach (self::BRANCHES as $branch) {
            Branch::firstOrCreate(
                ['workspace_id' => $workspace->id, 'slug' => $branch['slug']],
                ['name' => $branch['name'], 'address' => $branch['address'], 'is_active' => true],
            );
        }
    }
}
