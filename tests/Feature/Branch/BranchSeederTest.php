<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\BranchSeeder;
use Database\Seeders\WorkspaceSeeder;

it('seeds the three Housing_4_Raajje branches into the default workspace', function () {
    config(['workspaces.default_workspace_slug' => 'default']);
    $this->seed(WorkspaceSeeder::class);
    $this->seed(BranchSeeder::class);

    $workspace = Workspace::query()->where('slug', 'default')->firstOrFail();

    $branches = Branch::query()->where('workspace_id', $workspace->id)->orderBy('id')->get();

    expect($branches)->toHaveCount(3)
        ->and($branches->pluck('name')->all())->toBe(['Malé Branch', 'Hulhumalé Branch', 'Villingili Branch'])
        ->and($branches->pluck('slug')->all())->toBe(['male', 'hulhumale', 'villingili'])
        ->and($branches->every(fn (Branch $b) => $b->workspace_id === $workspace->id))->toBeTrue()
        ->and($branches->every(fn (Branch $b) => $b->is_active))->toBeTrue();
});

it('is idempotent — re-seeding never duplicates branches', function () {
    config(['workspaces.default_workspace_slug' => 'default']);
    $this->seed(WorkspaceSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(BranchSeeder::class);

    expect(Branch::query()->count())->toBe(3);
});

it('skips quietly when the default workspace does not exist', function () {
    config(['workspaces.default_workspace_slug' => 'ghost-workspace']);

    $this->seed(BranchSeeder::class);

    expect(Branch::query()->count())->toBe(0);
});
