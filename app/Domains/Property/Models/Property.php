<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Files\Contracts\FileOwner;
use App\Domains\Files\Models\Concerns\HasFiles;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\PropertyOperationalStatus;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Property — the approved physical record (Phase R2, FINAL-INTEGRATED-SCHEMA
 * §2.3.1). Created ONLY from an approved registration (or seeded). There is
 * deliberately no owner column: ownership is the dated property_ownerships
 * history. Documents ride the kit's file system through the FileOwner
 * contract (morph alias `property`); property_media rows are gallery
 * metadata over those file_items.
 *
 * Lifecycle axes that must never be conflated:
 *  - operational_status: the whole asset's condition (this model);
 *  - unit condition: PropertyUnit::operational_status;
 *  - listing availability: property_listings (R3);
 *  - occupancy: derived from the active lease (R6), never stored.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $property_code
 * @property int $property_type_id
 * @property string $name
 * @property string|null $description
 * @property int $island_id
 * @property int|null $local_area_id
 * @property string|null $house_name
 * @property string|null $plot_name
 * @property string|null $goalhi
 * @property string|null $address_line
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $year_built
 * @property int|null $total_floors
 * @property PropertyOperationalStatus $operational_status
 * @property int $branch_id
 * @property int $created_by_user_id
 * @property int|null $updated_by_user_id
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 * @property-read PropertyType $propertyType
 * @property-read Island $island
 * @property-read LocalArea|null $localArea
 * @property-read Branch $branch
 * @property-read User $creator
 * @property-read User|null $updater
 * @property-read Collection<int, PropertyUnit> $units
 * @property-read Collection<int, PropertyOwnership> $ownerships
 * @property-read Collection<int, PropertyManagementAgreement> $agreements
 * @property-read Collection<int, PropertyMedia> $media
 */
class Property extends Model implements FileOwner
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasFiles;
    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'workspace_id',
        'property_code',
        'property_type_id',
        'name',
        'description',
        'island_id',
        'local_area_id',
        'house_name',
        'plot_name',
        'goalhi',
        'address_line',
        'latitude',
        'longitude',
        'year_built',
        'total_floors',
        'operational_status',
        'branch_id',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'property_type_id' => 'integer',
        'island_id' => 'integer',
        'local_area_id' => 'integer',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'year_built' => 'integer',
        'total_floors' => 'integer',
        'operational_status' => PropertyOperationalStatus::class,
        'branch_id' => 'integer',
        'created_by_user_id' => 'integer',
        'updated_by_user_id' => 'integer',
        'deleted_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'description', 'operational_status', 'branch_id', 'address_line', 'house_name', 'plot_name', 'goalhi'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('property');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<PropertyType, $this>
     */
    public function propertyType(): BelongsTo
    {
        return $this->belongsTo(PropertyType::class);
    }

    /**
     * @return BelongsTo<Island, $this>
     */
    public function island(): BelongsTo
    {
        return $this->belongsTo(Island::class);
    }

    /**
     * @return BelongsTo<LocalArea, $this>
     */
    public function localArea(): BelongsTo
    {
        return $this->belongsTo(LocalArea::class);
    }

    /**
     * The serving branch — composite workspace-safe FK; derived from
     * branch_service_areas at approval, staff-adjustable (BR-20).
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
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * The rentable units (composite workspace-safe FK, RESTRICT).
     *
     * @return HasMany<PropertyUnit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(PropertyUnit::class);
    }

    /**
     * The dated ownership history (never a single owner column).
     *
     * @return HasMany<PropertyOwnership, $this>
     */
    public function ownerships(): HasMany
    {
        return $this->hasMany(PropertyOwnership::class);
    }

    /**
     * The management mandates (fee-rule source for R7).
     *
     * @return HasMany<PropertyManagementAgreement, $this>
     */
    public function agreements(): HasMany
    {
        return $this->hasMany(PropertyManagementAgreement::class);
    }

    /**
     * Gallery metadata rows (over file_items; CASCADE with the property).
     *
     * @return HasMany<PropertyMedia, $this>
     */
    public function media(): HasMany
    {
        return $this->hasMany(PropertyMedia::class);
    }

    /**
     * The primary gallery image, if one is set (partial unique index makes
     * at most one).
     */
    public function primaryMedia(): ?PropertyMedia
    {
        return $this->media()->primary()->first();
    }

    // ── Ownership derivation ────────────────────────────────────────────────

    /**
     * Current ownership rows: valid_from ≤ today, valid_until NULL or in the
     * future. Superseded rows are history and stay in the database forever.
     *
     * @return Collection<int, PropertyOwnership>
     */
    public function currentOwnerships(): Collection
    {
        $today = now()->toDateString();

        return $this->ownerships()
            ->with('ownerProfile')
            ->whereDate('valid_from', '<=', $today)
            ->orderBy('valid_from')
            ->get()
            ->filter(fn (PropertyOwnership $row): bool => $row->isCurrent());
    }

    /**
     * The sum of the current ownership shares (NULL shares count as
     * undivided and are excluded from the percentage sum).
     */
    public function currentOwnershipSum(): float
    {
        return (float) $this->currentOwnerships()
            ->filter(fn (PropertyOwnership $row): bool => $row->ownership_percentage !== null)
            ->sum('ownership_percentage');
    }

    /**
     * @return Collection<int, OwnerProfile>
     */
    public function currentOwnerProfiles(): Collection
    {
        return $this->currentOwnerships()
            ->map(fn (PropertyOwnership $row) => $row->ownerProfile)
            ->filter()
            ->values();
    }

    // ── Management agreements ───────────────────────────────────────────────

    /**
     * The active management agreement — the mandate whose fee terms the R7
     * fee calculator snapshots.
     */
    public function activeAgreement(): ?PropertyManagementAgreement
    {
        return $this->agreements()->where('status', 'active')->first();
    }

    /**
     * Service invariant: effective ranges for one property must not overlap.
     * Called by every agreement-writing path (R2 seeder; later endpoints).
     *
     * @throws InvalidArgumentException on overlap
     */
    public function assertNoAgreementOverlap(
        string $effectiveFrom,
        ?string $effectiveUntil = null,
        ?int $ignoreAgreementId = null,
    ): void {
        $overlapping = $this->agreements()
            ->when($ignoreAgreementId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreAgreementId))
            ->where('effective_from', '<=', $effectiveUntil ?? '9999-12-31')
            ->where(fn (Builder $q): Builder => $q
                ->whereNull('effective_until')
                ->orWhere('effective_until', '>=', $effectiveFrom))
            ->exists();

        if ($overlapping) {
            throw new InvalidArgumentException('The effective range overlaps an existing management agreement for this property.');
        }
    }

    // ── FileOwner contract (documents ride the kit file system) ─────────────

    /**
     * Document access follows the properties module's own capability:
     * `manage properties` manages the tree; `view properties` reads it.
     */
    public function canManageFiles(User $user, ?Workspace $workspace = null): bool
    {
        return $user->isSuperAdmin() || $user->can('manage all files') || $user->can('manage properties');
    }

    public function canViewFiles(User $user, ?Workspace $workspace = null): bool
    {
        return $this->canManageFiles($user, $workspace) || $user->can('view properties');
    }
}
