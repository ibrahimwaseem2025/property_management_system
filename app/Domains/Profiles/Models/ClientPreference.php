<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Models;

use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ClientPreference — a structured search-preference row (master blueprint
 * §6.4). The ONLY input the R4 matching engine reads. One is_default row
 * per client (partial unique index + service check), plus optional named
 * saved searches. The preferred-location pivots hang off the PROFILE (see
 * ClientProfile::preferredIslands etc.), not this row.
 *
 * BR-15: no sex, no date_of_birth, nowhere, never.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $client_profile_id
 * @property string|null $preference_name NULL for the default row
 * @property int|null $min_bedrooms
 * @property int|null $max_bedrooms
 * @property string|null $min_budget
 * @property string|null $max_budget
 * @property string $currency
 * @property string|null $furnished_preference
 * @property int|null $preferred_lease_months
 * @property bool $is_default
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 * @property-read ClientProfile $clientProfile
 */
class ClientPreference extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    protected $fillable = [
        'workspace_id',
        'client_profile_id',
        'preference_name',
        'min_bedrooms',
        'max_bedrooms',
        'min_budget',
        'max_budget',
        'currency',
        'furnished_preference',
        'preferred_lease_months',
        'is_default',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'client_profile_id' => 'integer',
        'min_bedrooms' => 'integer',
        'max_bedrooms' => 'integer',
        'min_budget' => 'decimal:2',
        'max_budget' => 'decimal:2',
        'is_default' => 'boolean',
        'preferred_lease_months' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<ClientProfile, $this>
     */
    public function clientProfile(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class, 'client_profile_id');
    }

    /**
     * The default preference row for a client.
     *
     * @param  Builder<ClientPreference>  $query
     * @return Builder<ClientPreference>
     */
    public function scopeDefault(Builder $query): Builder
    {
        return $query->where('is_default', true);
    }

    /**
     * The criteria surface the matching engine may read — the stable shape
     * R4 consumes. Deliberately narrow; adding a criterion means adding it
     * here AND passing the BR-15 test (never sex / date of birth).
     *
     * @return array<string, mixed>
     */
    public function matchingCriteria(): array
    {
        return [
            'min_bedrooms' => $this->min_bedrooms,
            'max_bedrooms' => $this->max_bedrooms,
            'min_budget' => $this->min_budget,
            'max_budget' => $this->max_budget,
            'furnished_preference' => $this->furnished_preference,
            'currency' => $this->currency,
            'preferred_lease_months' => $this->preferred_lease_months,
            'preferred_island_ids' => $this->clientProfile->preferredIslands()->pluck('islands.id'),
            'preferred_local_area_ids' => $this->clientProfile->preferredLocalAreas()->pluck('local_areas.id'),
            'preferred_property_type_ids' => $this->clientProfile->preferredPropertyTypes()->pluck('property_types.id'),
        ];
    }

    /**
     * The shape of matchingCriteria() for the BR-15 static test (no
     * protected demographic key may ever appear here).
     *
     * @return array<int, string>
     */
    public function matchingCriteriaShape(): array
    {
        return array_keys(array_merge([
            'min_bedrooms' => null, 'max_bedrooms' => null,
            'min_budget' => null, 'max_budget' => null,
            'furnished_preference' => null, 'currency' => null,
            'preferred_lease_months' => null,
            'preferred_island_ids' => [], 'preferred_local_area_ids' => [],
            'preferred_property_type_ids' => [],
        ]));
    }
}
