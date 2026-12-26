<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Controllers;

use App\Domains\Viewings\Services\OwnerInsightsQuery;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W2 — the OWNER insights read (02-VIEWINGS-HTTP.md §B/§F): the one read
 * surface that crosses the staff/owner privacy boundary, and it returns
 * ONLY the anonymised aggregates.
 *
 * The owner identity is derived from the authenticated user's
 * workspace-scoped OwnerProfile — NEVER an owner_profile_id request
 * parameter. A user with no owner profile in the active workspace gets a
 * 404 (no disclosure whether an owner profile exists elsewhere). The
 * payload is OwnerInsightsQuery::forOwner() verbatim: exact keys
 * (total_viewings_completed, reason_responses, min_responses,
 * percentages_disclosed, reason_percentages, timeline) and timeline
 * entries of exactly {date, interested, owner_summary} — no raw viewing
 * rows, no client identity, no verbatim comments (UD-17/BR-45).
 */
final class OwnerInsightsController extends Controller
{
    public function show(Request $request): Response
    {
        $workspace = $this->currentTenant($request);

        $owner = $request->user()->ownerProfileIn($workspace);

        if ($owner === null) {
            abort(404);
        }

        return Inertia::render('Viewings/OwnerInsights', [
            'insights' => app(OwnerInsightsQuery::class)->forOwner($owner),
        ]);
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }
}
