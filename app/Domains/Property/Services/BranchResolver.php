<?php

declare(strict_types=1);

namespace App\Domains\Property\Services;

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * BranchResolver — island → branch derivation from the SEEDED coverage
 * mapping (BR-20): `branch_service_areas` decides which branch serves a
 * location; nothing is hardcoded. One active covering branch ⇒ deterministic
 * result. Several ⇒ the resolver refuses to guess: it surfaces
 * candidates() and the staff member adjusts (the resolver accepts a chosen
 * branch — but ONLY one that actively covers the island). Archived branches
 * never serve new registrations (BR-07). Everything is workspace-scoped.
 */
class BranchResolver
{
    /**
     * Every ACTIVE branch covering the island in the given workspace.
     *
     * @return Collection<int, Branch>
     */
    public function candidates(int $workspaceId, int $islandId): Collection
    {
        $branchIds = BranchServiceArea::query()
            ->withoutGlobalScope('workspace')
            ->where('workspace_id', $workspaceId)
            ->where('island_id', $islandId)
            ->pluck('branch_id');

        return Branch::query()
            ->withoutGlobalScope('workspace')
            ->whereKey($branchIds)
            ->where('branches.is_active', true)
            ->orderBy('branches.id')
            ->get();
    }

    /**
     * Derive the serving branch for a registration/approval:
     *  - with a staff-chosen branch: accepted only when it ACTIVELY covers
     *    the island (BR-07 archived, unassigned or foreign branches refused);
     *  - without: deterministic when exactly one active branch covers the
     *    island — never a guess when several do (candidates() instead).
     *
     * @throws ModelNotFoundException no (unambiguous) active coverage
     */
    public function resolve(int $workspaceId, int $islandId, ?int $preferredBranchId = null): Branch
    {
        $candidates = $this->candidates($workspaceId, $islandId);

        if ($preferredBranchId !== null) {
            $chosen = $candidates->firstWhere('id', $preferredBranchId);

            if ($chosen === null) {
                throw (new ModelNotFoundException)->setModel(Branch::class, [$preferredBranchId]);
            }

            return $chosen;
        }

        if ($candidates->count() === 1) {
            return $candidates->sole();
        }

        // Zero coverage, or ambiguity the staff must resolve.
        throw (new ModelNotFoundException)->setModel(Branch::class);
    }
}
