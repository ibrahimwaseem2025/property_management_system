<?php

declare(strict_types=1);

namespace App\Domains\Listings\Http\Controllers;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Listings\Exceptions\InvalidListingTransition;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Policies\ListingPolicy;
use App\Domains\Listings\Services\ListingLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * H3.1a/b — the STAFF listing surface over the ST-02 publication
 * lifecycle: branch-scoped reads (UD-01 via BranchAccess), the lifecycle
 * transitions (publish / suspend / withdraw — republish-after-suspension
 * rides the publish endpoint because the approved transition map makes
 * `withdrawn` terminal), and the status history.
 *
 * Controllers stay thin: authorization in the policy (+ BranchAccess on
 * the staff paths), lifecycle rules in ListingLifecycle, HTTP shaping
 * here. Business validation failures map to 422.
 */
final class ListingController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view listings') || $user->can('manage listings');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $unrestricted = $branchAccess->isUnrestricted($user, $workspace->id);
        $visibleBranchIds = $unrestricted ? null : $branchAccess->branchIdsFor($user, $workspace->id);

        $listings = PropertyListing::query()
            ->with(['branch:id,name', 'unit:id,unit_code,bedrooms', 'property:id,property_code,name'])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('property_listings.branch_id', $visibleBranchIds))
            ->when($request->filled('publication_status'), fn (Builder $q) => $q->where('publication_status', (string) $request->string('publication_status')))
            ->when($request->filled('availability_status'), fn (Builder $q) => $q->where('availability_status', (string) $request->string('availability_status')))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('property_listings.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('property_listings.branch_id', $requested);
            })
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('listing_reference', $op, $like)
                        ->orWhere('title', $op, $like);
                });
            })
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Listings/Index', [
            'listings' => [
                'data' => collect($listings->items())->map(fn (PropertyListing $row): array => $this->row($row)),
                'current_page' => $listings->currentPage(),
                'last_page' => $listings->lastPage(),
                'total' => $listings->total(),
                'per_page' => $listings->perPage(),
            ],
            'can_publish' => $user->can('publish listings'),
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'filters' => [
                'q' => $request->string('q')->toString() ?: null,
                'publication_status' => $request->string('publication_status')->toString() ?: null,
                'availability_status' => $request->string('availability_status')->toString() ?: null,
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
            ],
        ]);
    }

    public function show(Request $request, PropertyListing $propertyListing): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertView($user, $workspace, $propertyListing);

        $propertyListing->load(['branch:id,name', 'unit:id,unit_code,bedrooms,bathrooms', 'property:id,property_code,name']);

        return Inertia::render('Listings/Show', [
            'listing' => $this->detail($propertyListing),
            'can_publish' => $user->can('publish listings'),
        ]);
    }

    public function statusHistory(Request $request, PropertyListing $propertyListing): Response
    {
        $workspace = $this->currentTenant($request);
        $this->assertView($request->user(), $workspace, $propertyListing);

        return Inertia::render('Listings/StatusHistory', [
            'listing' => ['id' => $propertyListing->id, 'listing_reference' => $propertyListing->listing_reference],
            'history' => $propertyListing->statusHistory()->orderBy('id')->get()->map(fn (ListingStatusHistory $row): array => [
                'id' => $row->id,
                'old_status' => $row->old_status,
                'new_status' => $row->new_status,
                'changed_by_user_id' => $row->changed_by_user_id,
                'created_at' => $row->created_at?->toISOString(),
            ]),
        ]);
    }

    public function publish(Request $request, PropertyListing $propertyListing, ListingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ListingPolicy)->publish($user, $propertyListing, $workspace), 404);

        $this->runTransition(fn () => $lifecycle->publish($propertyListing, $user), $propertyListing);

        $this->broadcastResourceChanged('listings', 'updated', $propertyListing->id, $propertyListing->workspace_id);

        return back()->with('success', __('listings.published'));
    }

    public function suspend(Request $request, PropertyListing $propertyListing, ListingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ListingPolicy)->publish($user, $propertyListing, $workspace), 404);

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->runTransition(fn () => $lifecycle->suspend($propertyListing, $user, (string) $data['reason']), $propertyListing);

        $this->broadcastResourceChanged('listings', 'updated', $propertyListing->id, $propertyListing->workspace_id);

        return back()->with('success', __('listings.suspended'));
    }

    public function withdraw(Request $request, PropertyListing $propertyListing, ListingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ListingPolicy)->publish($user, $propertyListing, $workspace), 404);

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->runTransition(fn () => $lifecycle->withdraw($propertyListing, $user, (string) $data['reason']), $propertyListing);

        $this->broadcastResourceChanged('listings', 'updated', $propertyListing->id, $propertyListing->workspace_id);

        return back()->with('success', __('listings.withdrawn'));
    }

    private function runTransition(callable $operation, PropertyListing $propertyListing): void
    {
        try {
            $operation();
        } catch (InvalidListingTransition $exception) {
            // The approved transition map is authoritative: an illegal move
            // (e.g. republishing a WITHDRAWN — terminal — offer) is a
            // business validation failure, not a server error.
            throw ValidationException::withMessages([
                'publication_status' => $exception->getMessage(),
            ]);
        }
    }

    private function assertView(User $user, Workspace $workspace, PropertyListing $propertyListing): void
    {
        $policy = new ListingPolicy;

        $staffAllowed = ($user->can('view listings') || $user->can('manage listings'))
            && $policy->view($user, $propertyListing, $workspace);
        $isOwn = $policy->viewOwn($user, $propertyListing, $workspace);
        abort_unless($staffAllowed || $isOwn, 404);
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }

    private function row(PropertyListing $row): array
    {
        return [
            'id' => $row->id,
            'listing_reference' => $row->listing_reference,
            'title' => $row->title,
            'monthly_rent' => $row->monthly_rent,
            'currency_code' => $row->currency_code,
            'publication_status' => $row->publication_status->value,
            'availability_status' => $row->availability_status->value,
            'expires_at' => $row->expires_at?->toISOString(),
            'branch' => $row->branch->only(['id', 'name']),
            'unit' => $row->unit->only(['id', 'unit_code', 'bedrooms']),
            'property' => $row->property->only(['id', 'property_code', 'name']),
        ];
    }

    private function detail(PropertyListing $propertyListing): array
    {
        return [
            ...$this->row($propertyListing),
            'available_from' => $propertyListing->available_from?->toDateString(),
            'bedrooms' => $propertyListing->unit->bedrooms,
            'bathrooms' => $propertyListing->unit->bathrooms,
        ];
    }
}
