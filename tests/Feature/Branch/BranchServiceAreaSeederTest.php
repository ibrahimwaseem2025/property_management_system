<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\BranchSeeder;
use Database\Seeders\BranchServiceAreaSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\WorkspaceSeeder;

// Phase 01 initial coverage data: each of the three Housing_4_Raajje branches
// covers the island it physically sits on (Malé → Malé, Hulhumalé →
// Hulhumalé, Villingili → Villingili). The mapping is seeded DATA, never
// hardcoded — property registration in later phases resolves the covering
// branch from the property's island through this table.

it('seeds each branch covering its own island in the default workspace', function () {
    config(['workspaces.default_workspace_slug' => 'default']);
    $this->seed(WorkspaceSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(BranchServiceAreaSeeder::class);

    $workspace = Workspace::query()->where('slug', 'default')->firstOrFail();

    $coverage = BranchServiceArea::query()
        ->where('workspace_id', $workspace->id)
        ->get()
        ->map(fn (BranchServiceArea $area): string => Branch::query()->findOrFail($area->branch_id)->slug.' → '.Island::query()->findOrFail($area->island_id)->name)
        ->sort()
        ->values()
        ->all();

    expect($coverage)->toBe([
        'hulhumale → Hulhumalé',
        'male → Malé',
        'villingili → Villingili',
    ])
        ->and(BranchServiceArea::query()->count())->toBe(3);
});

it('is idempotent — re-seeding never duplicates coverage', function () {
    config(['workspaces.default_workspace_slug' => 'default']);
    $this->seed(WorkspaceSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(BranchServiceAreaSeeder::class);
    $this->seed(BranchServiceAreaSeeder::class);

    expect(BranchServiceArea::query()->count())->toBe(3);
});

it('skips quietly when the default workspace does not exist', function () {
    config(['workspaces.default_workspace_slug' => 'ghost-workspace']);

    // No WorkspaceSeeder: the configured default workspace never exists.
    $this->seed(BranchServiceAreaSeeder::class);

    expect(BranchServiceArea::query()->count())->toBe(0);
});

it('skips quietly when a matching island is missing', function () {
    config(['workspaces.default_workspace_slug' => 'default']);
    $this->seed(WorkspaceSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(BranchSeeder::class);
    // Simulate an organisation that hasn't got the Villingili island row yet.
    Island::query()->where('name', 'Villingili')->delete();

    $this->seed(BranchServiceAreaSeeder::class);

    expect(BranchServiceArea::query()->count())->toBe(2);
});
