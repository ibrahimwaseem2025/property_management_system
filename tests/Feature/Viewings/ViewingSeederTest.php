<?php

declare(strict_types=1);

use App\Domains\Viewings\Enums\ViewingStatus;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedback;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ViewingDemoSeeder;

use function Pest\Laravel\seed;

/**
 * Phase R5 — the ViewingDemoSeeder dataset contract (roadmap §R5/§5): one
 * COMPLETED viewing with structured feedback (interested + PRICE_HIGH +
 * owner_summary; the raw client comment stays staff-only) and one
 * SCHEDULED viewing. Rides the acquisition slice for its clients.
 */
beforeEach(function () {
    config(['workspaces.default_workspace_slug' => 'default']);

    $this->seed([
        RoleAndPermissionSeeder::class,
        WorkspaceSeeder::class,
        UserSeeder::class,
        ModuleSeeder::class,
        GeographySeeder::class,
        BranchSeeder::class,
        BranchServiceAreaSeeder::class,
        PropertyTypeSeeder::class,
        ViewingFeedbackCategorySeeder::class,
        ProfileDemoSeeder::class,
        PropertyDemoSeeder::class,
        ListingDemoSeeder::class,
        AcquisitionDemoSeeder::class,
    ]);
});

function viewingDemoWorkspace(): Workspace
{
    return Workspace::query()->where('slug', (string) config('workspaces.default_workspace_slug', 'default'))->sole();
}

it('seeds one completed viewing with feedback and one scheduled viewing', function () {
    seed(ViewingDemoSeeder::class);

    $workspace = viewingDemoWorkspace();
    $viewings = Viewing::query()->where('workspace_id', $workspace->id)->with('listing')->get();

    expect($viewings)->toHaveCount(2);

    $completed = $viewings->first(fn (Viewing $v): bool => $v->status === ViewingStatus::Completed);
    $scheduled = $viewings->first(fn (Viewing $v): bool => $v->status === ViewingStatus::Scheduled);

    expect($completed)->not->toBeNull()
        ->and($completed->completed_at)->not->toBeNull()
        ->and($completed->staff_user_id)->not->toBeNull()
        ->and($scheduled)->not->toBeNull()
        ->and($scheduled->scheduled_at)->toBeGreaterThan(now());

    // The feedback record: interested, PRICE_HIGH, owner summary present —
    // and the raw comment never serialises through the anonymised surface.
    $feedback = ViewingFeedback::query()->where('viewing_id', $completed->id)->sole();
    expect($feedback->interested)->toBeTrue()
        ->and($feedback->owner_summary)->not->toBeNull()
        ->and($feedback->comments)->not->toBeNull() // staff-only storage
        ->and($feedback->categories()->pluck('code')->all())->toContain('PRICE_HIGH');

    // Both viewings reference the demo listings with snapshot FKs intact.
    foreach ($viewings as $viewing) {
        expect($viewing->listing)->not->toBeNull()
            ->and($viewing->property_id)->toBe($viewing->listing->property_id)
            ->and($viewing->branch_id)->toBe($viewing->listing->branch_id);
    }
});

it('is idempotent on re-seed', function () {
    seed(ViewingDemoSeeder::class);
    $workspace = viewingDemoWorkspace();
    $count = Viewing::query()->where('workspace_id', $workspace->id)->count();

    expect($count)->toBeGreaterThan(0);

    seed(ViewingDemoSeeder::class);

    expect(Viewing::query()->where('workspace_id', $workspace->id)->count())->toBe($count);
});

it('guards its prerequisites and skips instead of throwing', function () {
    $workspace = Workspace::factory()->create(['slug' => 'viewing-prereq']);
    config(['workspaces.default_workspace_slug' => 'viewing-prereq']);

    seed(ViewingDemoSeeder::class);

    expect(Viewing::query()->where('workspace_id', $workspace->id)->count())->toBe(0);
});
