<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use App\Domains\Property\Services\BranchResolver;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Phase R2 — branch derivation at submission/approval (BR-20): the covering
 * branch is resolved from `branch_service_areas`, never hardcoded. One
 * covering branch ⇒ deterministic; several ⇒ the resolver surfaces the
 * candidates and staff adjust (BR-20's staff-adjustable clause). Archived
 * branches never serve new registrations (BR-07), and nothing leaks across
 * workspaces.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->male = Island::factory()->create(['name' => 'Malé']);
    $this->hulhumale = Island::factory()->create(['name' => 'Hulhumalé']);
    $this->uncovered = Island::factory()->create(['name' => 'Thulusdhoo']);

    $this->maleBranch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Malé Branch',
        'is_active' => true,
    ]);
    $this->hulhumaleBranch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Hulhumalé Branch',
        'is_active' => true,
    ]);

    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->maleBranch->id,
        'island_id' => $this->male->id,
    ]);
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->hulhumaleBranch->id,
        'island_id' => $this->hulhumale->id,
    ]);
});

it('derives the single covering branch deterministically (BR-20)', function () {
    $resolver = app(BranchResolver::class);

    $resolved = $resolver->resolve($this->workspace->id, $this->male->id);

    expect($resolved->is($this->maleBranch))->toBeTrue();
});

it('throws when no active branch covers the island', function () {
    app(BranchResolver::class)->resolve($this->workspace->id, $this->uncovered->id);
})->throws(ModelNotFoundException::class);

it('refuses an archived branch: coverage by an inactive branch does not count (BR-07)', function () {
    $this->maleBranch->forceFill(['is_active' => false])->save();

    // The only coverage row for Malé now points at an archived branch —
    // resolution must fail rather than hand out an archived branch.
    app(BranchResolver::class)->resolve($this->workspace->id, $this->male->id);
})->throws(ModelNotFoundException::class);

it('resumes deterministic resolution when the branch is reactivated', function () {
    $this->maleBranch->forceFill(['is_active' => false])->save();
    expect(fn () => app(BranchResolver::class)->resolve($this->workspace->id, $this->male->id))
        ->toThrow(ModelNotFoundException::class);

    $this->maleBranch->forceFill(['is_active' => true])->save();

    expect(app(BranchResolver::class)->resolve($this->workspace->id, $this->male->id)->is($this->maleBranch))->toBeTrue();
});

it('lists every active covering branch when several cover the island', function () {
    $villingili = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Villingili Branch',
        'is_active' => true,
    ]);
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $villingili->id,
        'island_id' => $this->male->id,
    ]);

    $candidates = app(BranchResolver::class)->candidates($this->workspace->id, $this->male->id);

    expect($candidates)->toHaveCount(2)
        ->and($candidates->pluck('id'))->toContain($this->maleBranch->id)
        ->and($candidates->pluck('id'))->toContain($villingili->id);
});

it('excludes archived branches from the candidate list (BR-07)', function () {
    $archived = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Archived Branch',
        'is_active' => false,
    ]);
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $archived->id,
        'island_id' => $this->male->id,
    ]);

    $candidates = app(BranchResolver::class)->candidates($this->workspace->id, $this->male->id);

    expect($candidates)->toHaveCount(1)
        ->and($candidates->first()->is($this->maleBranch))->toBeTrue();
});

it('never resolves across workspaces — foreign coverage is invisible', function () {
    $foreign = Workspace::factory()->create();
    $foreignBranch = Branch::factory()->create([
        'workspace_id' => $foreign->id,
        'name' => 'Foreign Branch',
        'is_active' => true,
    ]);
    BranchServiceArea::factory()->create([
        'workspace_id' => $foreign->id,
        'branch_id' => $foreignBranch->id,
        'island_id' => $this->male->id,
    ]);

    // The foreign workspace resolves its own branch; our workspace neither
    // sees nor inherits it.
    expect(app(BranchResolver::class)->resolve($foreign->id, $this->male->id)->is($foreignBranch))->toBeTrue()
        ->and(app(BranchResolver::class)->resolve($this->workspace->id, $this->male->id)->is($this->maleBranch))->toBeTrue();
});

it('accepts a staff-chosen branch only when it actively covers the island', function () {
    $resolver = app(BranchResolver::class);

    // Staff adjustment to a covering branch — accepted.
    expect($resolver->resolve($this->workspace->id, $this->male->id, $this->maleBranch->id)->is($this->maleBranch))->toBeTrue();

    // Staff adjustment to a branch with NO coverage for this island — rejected.
    expect(fn () => $resolver->resolve($this->workspace->id, $this->male->id, $this->hulhumaleBranch->id))
        ->toThrow(ModelNotFoundException::class);

    // Staff adjustment to an archived branch — rejected (BR-07).
    $this->hulhumaleBranch->forceFill(['is_active' => false])->save();
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->hulhumaleBranch->id,
        'island_id' => $this->male->id,
    ]);
    expect(fn () => $resolver->resolve($this->workspace->id, $this->male->id, $this->hulhumaleBranch->id))
        ->toThrow(ModelNotFoundException::class);
});
