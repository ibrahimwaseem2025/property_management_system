<?php

declare(strict_types=1);

namespace App\Domains\Geography\Models;

use App\Domains\Profiles\Models\ClientProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Island — a physical island of the Maldives (master blueprint §3.3). The
 * location anchor later phases register properties against and that branch
 * coverage maps branches onto (branch_service_areas). Global reference data;
 * names are unique within their atoll.
 *
 * @property int $id
 * @property int $atoll_id
 * @property string $name
 * @property string|null $name_dv Dhivehi name — NULL until an authoritative source exists
 * @property string|null $island_code optional official code — NULL, never invented
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Atoll $atoll
 * @property-read Collection<int, LocalArea> $localAreas
 */
class Island extends Model
{
    use HasFactory;

    protected $fillable = [
        'atoll_id',
        'name',
        'name_dv',
        'island_code',
        'is_active',
    ];

    protected $casts = [
        'atoll_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * The atoll this island belongs to.
     *
     * @return BelongsTo<Atoll, $this>
     */
    public function atoll(): BelongsTo
    {
        return $this->belongsTo(Atoll::class);
    }

    /**
     * Wards / neighbourhoods inside this island.
     *
     * @return HasMany<LocalArea, $this>
     */
    public function localAreas(): HasMany
    {
        return $this->hasMany(LocalArea::class);
    }

    /**
     * Client profiles preferring this island (client_preferred_islands
     * pivot; reverse lookup for the R4 matching engine).
     *
     * @return BelongsToMany<ClientProfile, $this>
     */
    public function clientProfiles(): BelongsToMany
    {
        return $this->belongsToMany(
            ClientProfile::class,
            'client_preferred_islands',
            'island_id',
            'client_profile_id',
        );
    }

    /**
     * Active (non-retired) islands only.
     *
     * @param  Builder<Island>  $query
     * @return Builder<Island>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
