<?php

declare(strict_types=1);

namespace App\Domains\Listings\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Exceptions\InvalidListingTransition;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * PropertyListing — the client-visible advertisement of a unit (Phase R3,
 * FINAL-INTEGRATED-SCHEMA §2.4.1). Deliberately separate from the property
 * record, the unit's condition and the actual occupancy (the three-state
 * rule, §7.2). A listing is drafted PER UNIT.
 *
 * Write-path lockdown: `publication_status` and `availability_status` are
 * NOT mass-assignable. The publication axis is written only by
 * ListingLifecycle (forceFill); the availability axis has NO staff path —
 * `reserved` is stamped by the application service (R4), `rented`/
 * `available` ONLY by the lease service (R6), each with its own history
 * row. Factories (unguarded) and the demo seeder (forceFill + history) are
 * the dataset paths.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $property_id
 * @property int $property_unit_id
 * @property int $owner_profile_id
 * @property int $branch_id
 * @property string $listing_reference
 * @property string $title
 * @property string|null $description
 * @property string $monthly_rent
 * @property string $currency_code
 * @property int|null $minimum_lease_months
 * @property int|null $maximum_lease_months
 * @property ListingAvailabilityStatus $availability_status
 * @property ListingPublicationStatus $publication_status
 * @property Carbon|null $available_from
 * @property Carbon|null $published_at
 * @property Carbon|null $expires_at
 * @property int $created_by_user_id
 * @property int|null $approved_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Property $property
 * @property-read PropertyUnit $unit
 * @property-read OwnerProfile $ownerProfile
 * @property-read Branch $branch
 * @property-read User $creator
 * @property-read User|null $approver
 * @property-read Collection<int, ListingStatusHistory> $statusHistory
 */
class PropertyListing extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'property_id',
        'property_unit_id',
        'owner_profile_id',
        'branch_id',
        'listing_reference',
        'title',
        'description',
        'monthly_rent',
        'currency_code',
        'minimum_lease_months',
        'maximum_lease_months',
        'available_from',
        'created_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'property_id' => 'integer',
        'property_unit_id' => 'integer',
        'owner_profile_id' => 'integer',
        'branch_id' => 'integer',
        'monthly_rent' => 'decimal:2',
        'currency_code' => 'string',
        'minimum_lease_months' => 'integer',
        'maximum_lease_months' => 'integer',
        'availability_status' => ListingAvailabilityStatus::class,
        'publication_status' => ListingPublicationStatus::class,
        'available_from' => 'date',
        'published_at' => 'datetime',
        'expires_at' => 'datetime',
        'created_by_user_id' => 'integer',
        'approved_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        // The status axes are NOT logged here — listing_status_history is
        // their authoritative append-only walk.
        return LogOptions::defaults()
            ->logOnly(['title', 'description', 'monthly_rent', 'currency_code', 'minimum_lease_months', 'maximum_lease_months', 'available_from'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('property_listing');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * The advertised property (composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * The advertised unit — one listing per unit (composite workspace-safe
     * FK, RESTRICT).
     *
     * @return BelongsTo<PropertyUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(PropertyUnit::class, 'property_unit_id');
    }

    /**
     * The owner whose offer this is ("current owner at listing time";
     * composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<OwnerProfile, $this>
     */
    public function ownerProfile(): BelongsTo
    {
        return $this->belongsTo(OwnerProfile::class);
    }

    /**
     * The serving branch — the property's branch (composite workspace-safe
     * FK, RESTRICT).
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * The staff member whose publish action put the offer live
     * (`publish listings` permission).
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * @return HasMany<ListingStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ListingStatusHistory::class, 'listing_id');
    }

    // ── Publication helpers ─────────────────────────────────────────────────

    /**
     * Whether moving the publication axis to $target is legal under the
     * approved listing transition map.
     */
    public function canTransitionTo(ListingPublicationStatus $target): bool
    {
        return in_array($target->value, ListingPublicationStatus::transitions()[$this->publication_status->value] ?? [], true);
    }

    /**
     * Guard every publication write: illegal transitions fail loudly BEFORE
     * any mutation happens (service layer maps this to a friendly 422).
     *
     * @throws InvalidListingTransition
     */
    public function assertTransitionTo(ListingPublicationStatus $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw new InvalidListingTransition(
                "A listing in publication status '{$this->publication_status->value}' cannot move to '{$target->value}'.",
            );
        }
    }

    // ── Scopes ──────────────────────────────────────────────────────────────

    /**
     * The portal search surface: `published` + `available`, and the offer
     * window still open. A lapsed `expires_at` hides the row even before
     * the scheduled expire() transition runs — search must never surface a
     * dead offer (R3-D3).
     *
     * @param  Builder<PropertyListing>  $query
     * @return Builder<PropertyListing>
     */
    public function scopeSearchable(Builder $query): Builder
    {
        return $query
            ->where('publication_status', ListingPublicationStatus::Published->value)
            ->where('availability_status', ListingAvailabilityStatus::Available->value)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * @param  Builder<PropertyListing>  $query
     * @return Builder<PropertyListing>
     */
    public function scopePublicationStatus(Builder $query, ListingPublicationStatus|string $status): Builder
    {
        return $query->where(
            'publication_status',
            $status instanceof ListingPublicationStatus ? $status->value : $status,
        );
    }

    /**
     * @param  Builder<PropertyListing>  $query
     * @return Builder<PropertyListing>
     */
    public function scopeAvailabilityStatus(Builder $query, ListingAvailabilityStatus|string $status): Builder
    {
        return $query->where(
            'availability_status',
            $status instanceof ListingAvailabilityStatus ? $status->value : $status,
        );
    }
}
