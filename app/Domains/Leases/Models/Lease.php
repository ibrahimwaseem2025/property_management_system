<?php

declare(strict_types=1);

namespace App\Domains\Leases\Models;

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Models\Branch;
use App\Domains\Files\Contracts\FileOwner;
use App\Domains\Files\Models\Concerns\HasFiles;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Exceptions\InvalidLeaseTransition;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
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
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Lease — the legally relevant agreement (Phase R6, FINAL-INTEGRATED-
 * SCHEMA §2.7.1). The row snapshots the principal parties and terms at
 * signing; the walk runs through LeaseLifecycle ONLY (BR-51: executing
 * staff + creation evidence are immutable at the model level).
 *
 * Write-path lockdown: `status` is NOT mass-assignable. The lease is a
 * FileOwner (morph alias `lease`) — contract PDFs ride the kit file system.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $lease_reference
 * @property int|null $application_id
 * @property int $property_id
 * @property int $property_unit_id
 * @property int $owner_profile_id
 * @property int $client_profile_id
 * @property int $branch_id
 * @property int $executing_staff_user_id
 * @property int|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property int|null $renewed_from_lease_id
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property int $duration_months
 * @property string $monthly_rent
 * @property string $advance_amount
 * @property string $security_deposit_amount
 * @property string $currency_code
 * @property string $payment_frequency
 * @property LeaseStatus $status
 * @property string|null $council_registration_ref
 * @property Carbon|null $council_registered_on
 * @property Carbon|null $generated_at
 * @property Carbon|null $fully_signed_at
 * @property Carbon|null $activated_at
 * @property Carbon|null $terminated_at
 * @property string|null $termination_reason
 * @property Carbon|null $renewal_reminder_sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read RentalApplication|null $application
 * @property-read Property $property
 * @property-read PropertyUnit $unit
 * @property-read OwnerProfile $ownerProfile
 * @property-read ClientProfile $clientProfile
 * @property-read Branch $branch
 * @property-read User $executingStaff
 * @property-read User|null $approver
 * @property-read Lease|null $renewedFrom
 * @property-read Lease|null $successor
 * @property-read Collection<int, LeaseParty> $parties
 * @property-read Collection<int, LeaseDocument> $documents
 * @property-read Collection<int, LeaseSignature> $signatures
 * @property-read Collection<int, LeaseStatusHistory> $statusHistory
 */
class Lease extends Model implements FileOwner
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasFiles;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'lease_reference',
        'application_id',
        'property_id',
        'property_unit_id',
        'owner_profile_id',
        'client_profile_id',
        'branch_id',
        'executing_staff_user_id',
        'renewed_from_lease_id',
        'start_date',
        'end_date',
        'duration_months',
        'monthly_rent',
        'advance_amount',
        'security_deposit_amount',
        'currency_code',
        'payment_frequency',
        'council_registration_ref',
        'council_registered_on',
        'generated_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'application_id' => 'integer',
        'property_id' => 'integer',
        'property_unit_id' => 'integer',
        'owner_profile_id' => 'integer',
        'client_profile_id' => 'integer',
        'branch_id' => 'integer',
        'executing_staff_user_id' => 'integer',
        'approved_by_user_id' => 'integer',
        'renewed_from_lease_id' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
        'duration_months' => 'integer',
        'monthly_rent' => 'decimal:2',
        'advance_amount' => 'decimal:2',
        'security_deposit_amount' => 'decimal:2',
        'currency_code' => 'string',
        'payment_frequency' => 'string',
        'status' => LeaseStatus::class,
        'council_registered_on' => 'date',
        'generated_at' => 'datetime',
        'fully_signed_at' => 'datetime',
        'activated_at' => 'datetime',
        'terminated_at' => 'datetime',
        'renewal_reminder_sent_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    protected static function booted(): void
    {
        // BR-51: the executing staff and the lease's own evidence columns
        // are immutable once created — no update path may re-point them.
        static::updating(function (Lease $lease): void {
            if ($lease->isDirty('executing_staff_user_id')) {
                throw new RuntimeException('The executing staff of a lease is immutable (BR-51).');
            }

            if ($lease->isDirty('lease_reference')) {
                throw new RuntimeException('The lease reference is immutable once issued.');
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        // The status walk is NOT logged here — lease_status_history is its
        // authoritative append-only record; signatures/document versions
        // have their own trails.
        return LogOptions::defaults()
            ->logOnly(['monthly_rent', 'advance_amount', 'security_deposit_amount', 'payment_frequency', 'council_registration_ref'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('lease');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * The application this lease converted (provenance, SET NULL).
     *
     * @return BelongsTo<RentalApplication, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(RentalApplication::class, 'application_id');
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
     * The owner snapshot at signing (composite RESTRICT).
     *
     * @return BelongsTo<OwnerProfile, $this>
     */
    public function ownerProfile(): BelongsTo
    {
        return $this->belongsTo(OwnerProfile::class);
    }

    /**
     * The tenant snapshot at signing (composite RESTRICT).
     *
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
    public function executingStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executing_staff_user_id');
    }

    /**
     * The manager approval (BR-52; SET NULL).
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * The predecessor lease of a renewal (BR-59).
     *
     * @return BelongsTo<Lease, $this>
     */
    public function renewedFrom(): BelongsTo
    {
        return $this->belongsTo(Lease::class, 'renewed_from_lease_id');
    }

    /**
     * The successor lease, when this lease was renewed.
     *
     * @return HasOne<Lease, $this>
     */
    public function successor(): HasOne
    {
        return $this->hasOne(Lease::class, 'renewed_from_lease_id');
    }

    /**
     * The additional parties (co-tenants, guarantors, co-owners).
     *
     * @return HasMany<LeaseParty, $this>
     */
    public function parties(): HasMany
    {
        return $this->hasMany(LeaseParty::class, 'lease_id');
    }

    /**
     * The versioned contractual records.
     *
     * @return HasMany<LeaseDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(LeaseDocument::class, 'lease_id');
    }

    /**
     * Phase R7 — the receivable rows (advance + monthly rents) written
     * exclusively by Finance\ScheduleGenerator on the activation seam.
     *
     * @return HasMany<RentSchedule, $this>
     */
    public function schedules(): HasMany
    {
        return $this->hasMany(RentSchedule::class, 'lease_id');
    }

    /**
     * Phase R7 — the append-only cash ledger rows for this lease.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'lease_id');
    }

    /**
     * Phase R7 — the deposit liability container (UNIQUE per lease,
     * created by the activation seam; movements live in Finance\DepositService).
     *
     * @return HasOne<SecurityDeposit, $this>
     */
    public function securityDeposit(): HasOne
    {
        return $this->hasOne(SecurityDeposit::class, 'lease_id');
    }

    /**
     * Phase R7 — the agreement-driven fee rows of this lease.
     *
     * @return HasMany<ManagementFee, $this>
     */
    public function fees(): HasMany
    {
        return $this->hasMany(ManagementFee::class, 'lease_id');
    }

    /**
     * Phase R7 — the monthly owner payouts of this lease.
     *
     * @return HasMany<OwnerPayout, $this>
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(OwnerPayout::class, 'lease_id');
    }

    /**
     * The dual-signature evidence (denormalised lease reference).
     *
     * @return HasMany<LeaseSignature, $this>
     */
    public function signatures(): HasMany
    {
        return $this->hasMany(LeaseSignature::class, 'lease_id');
    }

    /**
     * @return HasMany<LeaseStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(LeaseStatusHistory::class, 'lease_id');
    }

    // ── Lifecycle helpers ───────────────────────────────────────────────────

    /**
     * Whether moving to $target is legal under the approved ST-05 map.
     */
    public function canTransitionTo(LeaseStatus $target): bool
    {
        return in_array($target->value, LeaseStatus::transitions()[$this->status->value] ?? [], true);
    }

    /**
     * Guard every status write: illegal transitions fail loudly BEFORE any
     * mutation happens (the service maps this to a friendly 422).
     *
     * @throws InvalidLeaseTransition
     */
    public function assertTransitionTo(LeaseStatus $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw new InvalidLeaseTransition(
                "A lease in status '{$this->status->value}' cannot move to '{$target->value}'.",
            );
        }
    }

    /** Whether this lease occupies its unit (BR-54's live set). */
    public function isLive(): bool
    {
        return in_array($this->status->value, LeaseStatus::live(), true);
    }

    /**
     * The unit's current live offer (the activation target), if any — the
     * lease carries no listing FK; the offer is found via the unit.
     */
    public function listing(): ?PropertyListing
    {
        return PropertyListing::query()
            ->where('workspace_id', $this->workspace_id)
            ->where('property_unit_id', $this->property_unit_id)
            ->orderByDesc('id')
            ->first();
    }

    // ── Scopes ──────────────────────────────────────────────────────────────

    /**
     * @param  Builder<Lease>  $query
     * @return Builder<Lease>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('status', LeaseStatus::live());
    }

    /**
     * @param  Builder<Lease>  $query
     * @return Builder<Lease>
     */
    public function scopeStatus(Builder $query, LeaseStatus|string $status): Builder
    {
        return $query->where('status', $status instanceof LeaseStatus ? $status->value : $status);
    }
}
