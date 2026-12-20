<?php

declare(strict_types=1);

namespace App\Domains\Listings\Http\Controllers;

use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * H3.1c — the authenticated CLIENT discovery surface (D-4: the prototype's
 * public marketplace stays descoped — this is an authenticated read only,
 * riding the shipped R3 search-visibility rules via `scopeSearchable`:
 * published + available + offer window still open).
 *
 * Any workspace member (client portal or staff preview) may search; no
 * listing permission is consulted because the surface exposes ONLY the
 * searchable rows and availability presentation — no private fields.
 */
final class ClientListingController extends Controller
{
    private const PER_PAGE = 20;

    private const MAX_PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'island_id' => ['nullable', 'integer'],
            'min_rent' => ['nullable', 'integer', 'min:0'],
            'max_rent' => ['nullable', 'integer', 'min:0'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:20'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $listings = PropertyListing::query()
            ->searchable()
            ->with(['unit:id,unit_code,bedrooms,bathrooms', 'property:id,property_code,name', 'branch:id,name'])
            ->when(($data['q'] ?? null) !== null && ($data['q'] ?? '') !== '', function (Builder $q) use ($data): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes((string) $data['q'], '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('title', $op, $like)
                        ->orWhere('description', $op, $like);
                });
            })
            ->when(isset($data['island_id']), fn (Builder $q) => $q->whereHas('property', fn (Builder $p) => $p->where('island_id', (int) $data['island_id'])))
            ->when(isset($data['min_rent']), fn (Builder $q) => $q->where('monthly_rent', '>=', (string) $data['min_rent']))
            ->when(isset($data['max_rent']), fn (Builder $q) => $q->where('monthly_rent', '<=', (string) $data['max_rent']))
            ->when(isset($data['bedrooms']), fn (Builder $q) => $q->whereHas('unit', fn (Builder $u) => $u->where('bedrooms', '>=', (int) $data['bedrooms'])))
            ->orderBy('monthly_rent')
            ->paginate(min((int) ($data['per_page'] ?? self::PER_PAGE), self::MAX_PER_PAGE))
            ->withQueryString();

        return Inertia::render('Listings/ClientIndex', [
            'listings' => [
                'data' => collect($listings->items())->map(fn (PropertyListing $row): array => $this->present($row)),
                'current_page' => $listings->currentPage(),
                'last_page' => $listings->lastPage(),
                'total' => $listings->total(),
                'per_page' => $listings->perPage(),
            ],
            'filters' => [
                'q' => $data['q'] ?? null,
                'island_id' => $data['island_id'] ?? null,
                'min_rent' => $data['min_rent'] ?? null,
                'max_rent' => $data['max_rent'] ?? null,
                'bedrooms' => $data['bedrooms'] ?? null,
            ],
        ]);
    }

    public function show(Request $request, PropertyListing $propertyListing): Response
    {
        $this->currentTenant($request);

        // Discovery only ever surfaces the searchable surface: a draft,
        // suspended, unavailable or lapsed offer is a 404 for the client
        // even with the id in hand (R3-D3 + the three-state lockdown).
        abort_unless(PropertyListing::query()
            ->searchable()
            ->whereKey($propertyListing->id)
            ->exists(), 404);

        $propertyListing->load(['unit:id,unit_code,bedrooms,bathrooms,area_sqm', 'property:id,property_code,name']);

        return Inertia::render('Listings/ClientShow', [
            'listing' => $this->present($propertyListing),
        ]);
    }

    /**
     * Availability presentation for the client: rent, window and unit facts
     * only — no owner identity, no internal notes, no publication
     * machinery beyond what the rules expose.
     */
    private function present(PropertyListing $propertyListing): array
    {
        return [
            'id' => $propertyListing->id,
            'listing_reference' => $propertyListing->listing_reference,
            'title' => $propertyListing->title,
            'description' => $propertyListing->description,
            'monthly_rent' => $propertyListing->monthly_rent,
            'currency_code' => $propertyListing->currency_code,
            'available_from' => $propertyListing->available_from?->toDateString(),
            'expires_at' => $propertyListing->expires_at?->toISOString(),
            'bedrooms' => $propertyListing->unit->bedrooms,
            'bathrooms' => $propertyListing->unit->bathrooms,
            'area_sqm' => $propertyListing->unit->area_sqm,
            'unit_code' => $propertyListing->unit->unit_code,
            'property' => $propertyListing->property->only(['id', 'property_code', 'name']),
            'branch' => $propertyListing->branch->only(['id', 'name']),
        ];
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
