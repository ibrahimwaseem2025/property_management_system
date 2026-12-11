<?php

declare(strict_types=1);

namespace App\Domains\Branches\Http\Controllers;

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Branch location coverage — the master blueprint §2.5 `branch_service_areas`
 * mapping "which islands does each operational branch cover". Part of the
 * Branch module (same `module:branch` gate, no separate registry row): the
 * coverage is configuration OF a branch, so the same access model applies as
 * staff assignments.
 *
 * Access model (mirrors BranchController):
 *  - View (index): any workspace member — `ResolveWorkspace` has already
 *    403'd non-members.
 *  - Manage (attach / detach): the `manage branches` permission via
 *    Workspace::canManageBranches; super-admins pass through Gate::before.
 *
 * A branch from another workspace 404s (assertBelongs); the composite FK
 * (workspace_id, branch_id) → branches(workspace_id, id) additionally makes a
 * cross-workspace coverage row impossible at the database level. No live
 * broadcast in this phase — coverage has no UI surface yet (documented in
 * the phase log).
 */
class BranchServiceAreaController extends Controller
{
    public function index(Request $request, Branch $branch): JsonResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);

        $areas = BranchServiceArea::query()
            ->where('workspace_id', $workspace->id)
            ->where('branch_id', $branch->id)
            ->with('island.atoll')
            ->orderBy('id')
            ->get()
            ->map(fn (BranchServiceArea $area): array => [
                'island_id' => $area->island_id,
                'island' => $area->island->name,
                'island_code' => $area->island->island_code,
                'atoll' => $area->island->atoll->name,
                'atoll_code' => $area->island->atoll->code,
                'attached_at' => $area->created_at?->toIso8601String(),
            ])
            ->all();

        return response()->json(['service_areas' => $areas]);
    }

    public function store(Request $request, Branch $branch): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $data = $request->validate(
            [
                // The island must exist, be an active reference row, and not
                // already be covered by this branch. The composite FK is the
                // workspace-safety backstop; uniqueness is validated here for
                // a friendly error.
                'island_id' => [
                    'required', 'integer',
                    Rule::exists('islands', 'id')->where('is_active', true),
                    Rule::unique('branch_service_areas', 'island_id')->where(
                        fn ($query) => $query
                            ->where('workspace_id', $workspace->id)
                            ->where('branch_id', $branch->id)
                    ),
                ],
            ],
            ['island_id.unique' => __('branch.service_area_already_covered')],
        );

        BranchServiceArea::create([
            'workspace_id' => $workspace->id,
            'branch_id' => $branch->id,
            'island_id' => (int) $data['island_id'],
        ]);

        return back()->with('success', __('branch.service_area_attached', ['name' => $branch->name]));
    }

    public function destroy(Request $request, Branch $branch, Island $island): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $area = BranchServiceArea::query()
            ->where('workspace_id', $workspace->id)
            ->where('branch_id', $branch->id)
            ->where('island_id', $island->id)
            ->first();

        abort_if($area === null, 404);

        $area->delete();

        return back()->with('success', __('branch.service_area_removed', ['name' => $branch->name]));
    }

    // ── Internals (same shape as every module controller) ────────────────────

    private function assertBelongs(Branch $branch, Workspace $workspace): void
    {
        abort_unless($branch->workspace_id === $workspace->id, 404);
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');
        if ($workspace instanceof Workspace) {
            return $workspace;
        }

        $slug = config('workspaces.default_workspace_slug');
        $fallback = $slug ? Workspace::query()->where('slug', $slug)->first() : null;
        abort_if($fallback === null, 404);

        return $fallback;
    }
}
