<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * Phase 01 initial branch location coverage: each of the three
 * Housing_4_Raajje branches covers the island it physically sits on
 * (Malé → Malé, Hulhumalé → Hulhumalé, Villingili → Villingili).
 *
 * The mapping is seeded DATA, never hardcoded — property registration in
 * later phases resolves the covering branch from the property's island
 * through branch_service_areas. Runs after GeographySeeder + BranchSeeder
 * (it matches branches by slug to islands by name); idempotent
 * (firstOrCreate) and tolerant like BranchSeeder — a missing workspace,
 * branch or island is warned about and skipped, never fatal.
 */
class BranchServiceAreaSeeder extends Seeder
{
    /**
     * Branch slug → island name it covers.
     *
     * @var array<string, string>
     */
    private const COVERAGE = [
        'male' => 'Malé',
        'hulhumale' => 'Hulhumalé',
        'villingili' => 'Villingili',
    ];

    public function run(): void
    {
        $slug = (string) config('workspaces.default_workspace_slug', 'default');
        $workspace = Workspace::query()->where('slug', $slug)->first();

        if ($workspace === null) {
            // Same tolerance as BranchSeeder: warn loudly instead of dying.
            $this->command->warn("Workspace '{$slug}' not found; skipping BranchServiceAreaSeeder. Run WorkspaceSeeder first.");

            return;
        }

        foreach (self::COVERAGE as $branchSlug => $islandName) {
            $branch = Branch::query()
                ->where('workspace_id', $workspace->id)
                ->where('slug', $branchSlug)
                ->first();

            if ($branch === null) {
                $this->command->warn("Branch '{$branchSlug}' not found in workspace '{$slug}'; skipping coverage row.");

                continue;
            }

            $island = Island::query()->where('name', $islandName)->first();

            if ($island === null) {
                $this->command->warn("Island '{$islandName}' not found; skipping coverage row for branch '{$branchSlug}'. Run GeographySeeder first.");

                continue;
            }

            BranchServiceArea::firstOrCreate([
                'workspace_id' => $workspace->id,
                'branch_id' => $branch->id,
                'island_id' => $island->id,
            ]);
        }
    }
}
