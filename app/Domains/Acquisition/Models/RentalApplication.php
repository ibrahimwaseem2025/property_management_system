<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Models;

use App\Domains\Acquisition\Enums\ApplicationSource;
use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Exceptions\InvalidApplicationTransition;
use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Models\Lease;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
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
 * RentalApplication — the client's formal request for a unit (Phase R4,
 * FINAL-INTEGRATED-SCHEMA §2.5.5). The listing, unit, client and branch
 * are snapshot references (RESTRICT); the status walks ST-03 through
 * ApplicationLifecycle ONLY.
 *
 * Write-path lockdown: `status` is NOT mass-assignable — `converted_to_lease`
 * is the lease service's exclusively (R6), and every other move goes
 * through the lifecycle with a history row. The BR-33 partial unique index
 * backs the one-open-per-(client,unit) rule at the engine level.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $application_reference
 * @property int $listing_id
 * @property int $property_unit_id
 * @property int $client_profile_id
 * @property int $branch_id
 * @property int|null $assigned_to_user_id
 * @property ApplicationSource $source
 * @property Carbon $requested_start_date
 * @property int $requested_duration_months
 * @property string|null $offered_monthly_rent
 * @property string $currency_code
 * @property string|null $message
 * @property ApplicationStatus $status
 * @property Carbon $submitted_at
 * @property int|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 * @property string|null $decision_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PropertyListing $listing
 * @property-read PropertyUnit $unit
 * @property-read ClientProfile $clientProfile
 * @property-read Branch $branch
 * @property-read User|null $assignedTo
 * @property-read User|null $reviewer
 * @property-read Lease|null $lease
 * @property-read Collection<int, ApplicationStatusHistory> $statusHistory
 */
class RentalApplication extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'application_reference',
        'listing_id',
        'property_unit_id',
        'client_profile_id',
        'branch_id',
        'assigned_to_user_id',
        'source',
        'requested_start_date',
        'requested_duration_months',
        'offered_monthly_rent',
        'currency_code',
        'message',
        'submitted_at',
        'reviewed_by_user_id',
        'reviewed_at',
        'decision_reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'listing_id' => 'integer',
        'property_unit_id' => 'integer',
        'client_profile_id' => 'integer',
        'branch_id' => 'integer',
        'assigned_to_user_id' => 'integer',
        'source' => ApplicationSource::class,
        'status' => ApplicationStatus::class,
        'requested_start_date' => 'date',
        'requested_duration_months' => 'integer',
        'offered_monthly_rent' => 'decimal:2',
        'currency_code' => 'string',
        'submitted_at' => 'datetime',
        'reviewed_by_user_id' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        // The status walk is NOT logged here — application_status_history is
        // its authoritative append-only record; decision reasons ride it.
        return LogOptions::defaults()
            ->logOnly(['message', 'offered_monthly_rent', 'assigned_to_user_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('rental_application');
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
     * The unit snapshot (composite RESTRICT).
     *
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
     * @return BelongsTo<User, $this>
     */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * The lease that converted this application (provenance, SET NULL).
     *
     * @return HasOne<Lease, $this>
     */
    public function lease(): HasOne
    {
        return $this->hasOne(Lease::class, 'application_id');
    }

    /**
     * @return HasMany<ApplicationStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ApplicationStatusHistory::class, 'application_id');
    }

    // ── Transition helpers ──────────────────────────────────────────────────

    /**
     * Whether moving to $target is legal under the approved ST-03 map.
     * converted_to_lease is deliberately unreachable here — the lease
     * service stamps it directly (R6 exclusivity).
     */
    public function canTransitionTo(ApplicationStatus $target): bool
    {
        return in_array($target->value, ApplicationStatus::transitions()[$this->status->value] ?? [], true);
    }

    /**
     * Guard every status write: illegal transitions fail loudly BEFORE any
     * mutation happens (the service maps this to a friendly 422).
     *
     * @throws InvalidApplicationTransition
     */
    public function assertTransitionTo(ApplicationStatus $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw new InvalidApplicationTransition(
                "An application in status '{$this->status->value}' cannot move to '{$target->value}'.",
            );
        }
    }

    /** Whether the application holds one of the BR-32/BR-33 "open" slots. */
    public function isOpen(): bool
    {
        return in_array($this->status->value, ApplicationStatus::open(), true);
    }

    // ── Queue scopes ────────────────────────────────────────────────────────

    /**
     * @param  Builder<RentalApplication>  $query
     * @return Builder<RentalApplication>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ApplicationStatus::open());
    }

    /**
     * @param  Builder<RentalApplication>  $query
     * @return Builder<RentalApplication>
     */
    public function scopeStatus(Builder $query, ApplicationStatus|string $status): Builder
    {
        return $query->where('status', $status instanceof ApplicationStatus ? $status->value : $status);
    }
}
