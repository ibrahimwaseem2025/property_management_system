<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Files\Contracts\FileOwner;
use App\Domains\Files\Models\Concerns\HasFiles;
use App\Domains\Leases\Models\Lease;
use App\Domains\Maintenance\Enums\MaintenanceCategory;
use App\Domains\Maintenance\Enums\MaintenancePriority;
use App\Domains\Maintenance\Enums\MaintenanceStatus;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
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
 * MaintenanceRequest — the ST-07 repair record (Phase R8, data-dictionary
 * §8.1). Handled by the PROPERTY's branch (BR-81 — derived at submission,
 * never staff-adjusted); the lease_id is the active-lease context of a
 * client report. Photos ride the kit file system through the FileOwner
 * contract (morph alias `maintenance_request`).
 *
 * Two visibility axes that must never be conflated:
 *  - is_owner_visible / is_client_visible: whether the PORTAL audience
 *    sees the request at all (staff can narrow per request);
 *  - maintenance_updates.visibility (BR-82): public rows flow into the
 *    portal payloads, internal rows are staff-only, ALWAYS.
 *
 * No soft delete — submitted→…→closed/cancelled are terminal states; the
 * history and updates keep the walk (the R6 lease doctrine).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $branch_id
 * @property int $property_id
 * @property int|null $lease_id
 * @property int $reported_by_user_id
 * @property MaintenanceCategory $category
 * @property MaintenancePriority $priority
 * @property string $title
 * @property string $description
 * @property MaintenanceStatus $status
 * @property int|null $assigned_to_user_id
 * @property Carbon|null $triaged_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $closed_at
 * @property string|null $resolution_notes
 * @property bool $is_owner_visible
 * @property bool $is_client_visible
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Property $property
 * @property-read Branch $branch
 * @property-read Lease|null $lease
 * @property-read User $reporter
 * @property-read User|null $assignee
 * @property-read Collection<int, MaintenanceUpdate> $updates
 * @property-read Collection<int, MaintenanceStatusHistory> $statusHistory
 * @property-read Collection<int, MaintenanceCost> $costs
 */
class MaintenanceRequest extends Model implements FileOwner
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasFiles;
    use LogsActivity;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'branch_id',
        'property_id',
        'lease_id',
        'reported_by_user_id',
        'category',
        'priority',
        'title',
        'description',
        'is_owner_visible',
        'is_client_visible',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'branch_id' => 'integer',
        'property_id' => 'integer',
        'lease_id' => 'integer',
        'reported_by_user_id' => 'integer',
        'category' => MaintenanceCategory::class,
        'priority' => MaintenancePriority::class,
        'status' => MaintenanceStatus::class,
        'assigned_to_user_id' => 'integer',
        'triaged_at' => 'datetime',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
        'is_owner_visible' => 'boolean',
        'is_client_visible' => 'boolean',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['category', 'priority', 'title', 'status', 'assigned_to_user_id', 'is_owner_visible', 'is_client_visible'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('maintenance');
    }

    // ── Relationships ────────────────────────────────────────────────────

    /** @return BelongsTo<Property, $this> */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Lease, $this> */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /** @return HasMany<MaintenanceUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(MaintenanceUpdate::class)->orderBy('id');
    }

    /** @return HasMany<MaintenanceStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(MaintenanceStatusHistory::class)->orderBy('id');
    }

    /** @return HasMany<MaintenanceCost, $this> */
    public function costs(): HasMany
    {
        return $this->hasMany(MaintenanceCost::class)->orderBy('id');
    }

    // ── Audience payloads (BR-82 + the portal flags) ─────────────────────

    /**
     * The update timeline shaped for an audience: `staff` sees everything;
     * `owner`/`client` see the public rows only, and only while their
     * portal visibility flag is on for this request.
     *
     * @return Collection<int, MaintenanceUpdate>
     */
    public function updatesFor(string $audience): Collection
    {
        if ($audience === 'owner' && ! $this->is_owner_visible) {
            return new Collection;
        }

        if ($audience === 'client' && ! $this->is_client_visible) {
            return new Collection;
        }

        return $this->updates()->visibleTo($audience)->get();
    }

    // ── FileOwner (photos ride the kit file system) ──────────────────────

    public function canManageFiles(User $user, ?Workspace $workspace = null): bool
    {
        return $user->isSuperAdmin() || $user->can('manage all files') || $user->can('manage maintenance');
    }

    public function canViewFiles(User $user, ?Workspace $workspace = null): bool
    {
        return $this->canManageFiles($user, $workspace)
            || $user->can('view maintenance')
            || $this->isPortalParty($user);
    }

    /**
     * Whether the user is one of this request's portal parties (the
     * reporter, a current owner of the property, or the active-lease
     * client) — the identity-based self-service surface.
     */
    public function isPortalParty(User $user): bool
    {
        if ($this->reported_by_user_id === $user->id) {
            return true;
        }

        if ($this->lease !== null && (int) $this->lease->clientProfile->user_id === (int) $user->id) {
            return true;
        }

        return $this->property->ownerships()
            ->whereNull('valid_until')
            ->whereHas('ownerProfile', fn (Builder $q) => $q->where('user_id', $user->id))
            ->exists();
    }
}
