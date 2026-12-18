<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Models;

use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Enums\ViewingStatus;
use App\Domains\Viewings\Exceptions\InvalidViewingTransition;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Viewing — one escorted visit, one row (Phase R5, FINAL-INTEGRATED-SCHEMA
 * §2.6.1). Deliberately counter-free: the owner dashboards derive every
 * metric from these rows (BR-43: only `completed` counts).
 *
 * Write-path lockdown: `status` and `completed_at` are NOT mass-assignable
 * — ViewingLifecycle owns the walk. `staff_notes` is staff-private; the
 * owner surfaces read ONLY the feedback's owner_summary aggregates.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $listing_id
 * @property int $property_id
 * @property int $property_unit_id
 * @property int $client_profile_id
 * @property int $branch_id
 * @property int|null $staff_user_id
 * @property int|null $inquiry_id
 * @property string $viewing_reference
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $completed_at
 * @property ViewingStatus $status
 * @property string|null $staff_notes
 * @property string|null $cancellation_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PropertyListing $listing
 * @property-read Property $property
 * @property-read PropertyUnit $unit
 * @property-read ClientProfile $clientProfile
 * @property-read Branch $branch
 * @property-read User|null $staff
 * @property-read ClientInquiry|null $inquiry
 * @property-read ViewingFeedback|null $feedback
 * @property-read Collection<int, ViewingStatusHistory> $statusHistory
 */
class Viewing extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'listing_id',
        'property_id',
        'property_unit_id',
        'client_profile_id',
        'branch_id',
        'staff_user_id',
        'inquiry_id',
        'viewing_reference',
        'scheduled_at',
        'staff_notes',
        'cancellation_reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'listing_id' => 'integer',
        'property_id' => 'integer',
        'property_unit_id' => 'integer',
        'client_profile_id' => 'integer',
        'branch_id' => 'integer',
        'staff_user_id' => 'integer',
        'inquiry_id' => 'integer',
        'scheduled_at' => 'datetime',
        'completed_at' => 'datetime',
        'status' => ViewingStatus::class,
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        // The status walk is NOT logged here — viewing_status_history is its
        // authoritative append-only record. staff_notes never enter the log.
        return LogOptions::defaults()
            ->logOnly(['scheduled_at', 'staff_user_id', 'cancellation_reason'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('viewing');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * @return BelongsTo<PropertyListing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class);
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * @return BelongsTo<PropertyUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(PropertyUnit::class, 'property_unit_id');
    }

    /**
     * @return BelongsTo<ClientProfile, $this>
     */
    public function clientProfile(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The escorting staff member (RESTRICT — completion evidence).
     *
     * @return BelongsTo<User, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_user_id');
    }

    /**
     * @return BelongsTo<ClientInquiry, $this>
     */
    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(ClientInquiry::class, 'inquiry_id');
    }

    /**
     * The one structured feedback record (UNIQUE(viewing_id)).
     *
     * @return HasOne<ViewingFeedback, $this>
     */
    public function feedback(): HasOne
    {
        return $this->hasOne(ViewingFeedback::class, 'viewing_id');
    }

    /**
     * @return HasMany<ViewingStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ViewingStatusHistory::class, 'viewing_id');
    }

    // ── Transition helpers ──────────────────────────────────────────────────

    /**
     * Whether moving to $target is legal under the approved ST-04 map.
     */
    public function canTransitionTo(ViewingStatus $target): bool
    {
        return in_array($target->value, ViewingStatus::transitions()[$this->status->value] ?? [], true);
    }

    /**
     * Guard every status write: illegal transitions fail loudly BEFORE any
     * mutation happens (the service maps this to a friendly 422).
     *
     * @throws InvalidViewingTransition
     */
    public function assertTransitionTo(ViewingStatus $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw new InvalidViewingTransition(
                "A viewing in status '{$this->status->value}' cannot move to '{$target->value}'.",
            );
        }
    }

    // ── Scopes ──────────────────────────────────────────────────────────────

    /**
     * The appointment book: everything not yet terminal.
     *
     * @param  Builder<Viewing>  $query
     * @return Builder<Viewing>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', [
            ViewingStatus::Completed->value,
            ViewingStatus::Cancelled->value,
            ViewingStatus::NoShow->value,
        ]);
    }

    /**
     * @param  Builder<Viewing>  $query
     * @return Builder<Viewing>
     */
    public function scopeStatus(Builder $query, ViewingStatus|string $status): Builder
    {
        return $query->where('status', $status instanceof ViewingStatus ? $status->value : $status);
    }
}
