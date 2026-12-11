<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Country;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use App\Domains\Profiles\Enums\ClientProfileStatus;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ClientProfile — a Client / Tenant's rental record (Phase R1, implements
 * AD-02/03/05/07). Workspace-scoped like the owner profile; the identity
 * document references the encrypted registry; contact + demographics +
 * budget snapshot live here.
 *
 * The legacy preference columns (preferred_islands / bedrooms / budget /
 * furnished) are retained as a transitional snapshot; the structured
 * ClientPreference rows (plus the preferred-location pivots on the
 * profile) are authoritative for matching from R4 onward. date_of_birth is
 * deliberately non-indexed, non-searchable, and never enters preference
 * criteria (BR-15).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property int|null $branch_id
 * @property int|null $identity_registry_id
 * @property int|null $managed_by_user_id
 * @property ClientProfileStatus $status
 * @property string|null $phone
 * @property string|null $alt_phone
 * @property Carbon|null $date_of_birth
 * @property string|null $nationality
 * @property int|null $nationality_country_id
 * @property int|null $household_size
 * @property string|null $preferred_islands transitional free text
 * @property int|null $min_bedrooms
 * @property int|null $max_bedrooms
 * @property string $furnished
 * @property string|null $max_rent_budget
 * @property string $currency
 * @property string|null $notes
 * @property Carbon|null $phone_verified_at
 * @property int|null $verified_by_user_id
 * @property Carbon|null $verified_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User $user
 * @property-read Branch|null $branch
 * @property-read IdentityRegistry|null $identityRegistry
 * @property-read User|null $manager
 * @property-read Country|null $nationalityCountry
 * @property-read User|null $verifier
 */
class ClientProfile extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'workspace_id',
        'user_id',
        'branch_id',
        'identity_registry_id',
        'managed_by_user_id',
        'status',
        'phone',
        'alt_phone',
        'date_of_birth',
        'nationality',
        'nationality_country_id',
        'household_size',
        'preferred_islands',
        'min_bedrooms',
        'max_bedrooms',
        'furnished',
        'max_rent_budget',
        'currency',
        'notes',
        'phone_verified_at',
        'verified_by_user_id',
        'verified_at',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'user_id' => 'integer',
        'branch_id' => 'integer',
        'identity_registry_id' => 'integer',
        'managed_by_user_id' => 'integer',
        'status' => ClientProfileStatus::class,
        'date_of_birth' => 'date',
        'nationality_country_id' => 'integer',
        'household_size' => 'integer',
        'min_bedrooms' => 'integer',
        'max_bedrooms' => 'integer',
        'max_rent_budget' => 'decimal:2',
        'phone_verified_at' => 'datetime',
        'verified_by_user_id' => 'integer',
        'verified_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Pinned to the central connection — the profile lives beside its user
     * and workspace rows.
     */
    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['phone', 'alt_phone', 'nationality', 'household_size', 'status', 'min_bedrooms', 'max_bedrooms', 'furnished', 'max_rent_budget', 'currency'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('client_profile');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<IdentityRegistry, $this>
     */
    public function identityRegistry(): BelongsTo
    {
        return $this->belongsTo(IdentityRegistry::class);
    }

    /**
     * The staff member who owns the client relationship (AR-33) — a current
     * assignment, SET NULL when the assignment dissolves.
     *
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'managed_by_user_id');
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function nationalityCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'nationality_country_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    /**
     * Structured preference rows — the ONLY matching input from R4 on.
     *
     * @return HasMany<ClientPreference, $this>
     */
    public function preferences(): HasMany
    {
        return $this->hasMany(ClientPreference::class, 'client_profile_id');
    }

    /**
     * The default preference row (create-on-demand helper for the service
     * layer; the DB enforces one default via the partial unique index).
     */
    public function defaultPreference(): ?ClientPreference
    {
        return $this->preferences()->firstWhere('is_default', true);
    }

    /**
     * Preferred islands — Phase 01 geography pivot.
     *
     * @return BelongsToMany<Island, $this>
     */
    public function preferredIslands(): BelongsToMany
    {
        return $this->belongsToMany(
            Island::class,
            'client_preferred_islands',
            'client_profile_id',
            'island_id',
        )->withPivot('created_at');
    }

    /**
     * Preferred local areas (wards / neighbourhoods).
     *
     * @return BelongsToMany<LocalArea, $this>
     */
    public function preferredLocalAreas(): BelongsToMany
    {
        return $this->belongsToMany(
            LocalArea::class,
            'client_preferred_local_areas',
            'client_profile_id',
            'local_area_id',
        )->withPivot('created_at');
    }

    /**
     * Preferred property types.
     *
     * @return BelongsToMany<PropertyType, $this>
     */
    public function preferredPropertyTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            PropertyType::class,
            'client_preferred_property_types',
            'client_profile_id',
            'property_type_id',
        )->withPivot('created_at');
    }

    /**
     * Attach (or re-point) this profile at a registry row of the SAME
     * workspace — the composite FK makes anything else impossible.
     */
    public function linkIdentity(IdentityRegistry $registry): static
    {
        $this->forceFill(['identity_registry_id' => $registry->id])->save();

        return $this;
    }

    public function isActive(): bool
    {
        return $this->status === ClientProfileStatus::Active;
    }
}
