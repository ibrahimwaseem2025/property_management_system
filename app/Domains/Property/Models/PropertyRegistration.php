<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\RegistrationStatus;
use App\Domains\Property\Exceptions\InvalidRegistrationTransition;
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
 * PropertyRegistration — the owner's Apartment Registration Form (Phase R2,
 * FINAL-INTEGRATED-SCHEMA §2.3.3): a submission, never directly a rentable
 * record. The status walk is ST-01; every transition goes through
 * PropertyLifecycle, which validates against the transition map and writes
 * the history row. Approval is the single conversion point into
 * property + unit + ownership (atomic, with approved_property_id set).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $owner_profile_id
 * @property int|null $branch_id
 * @property int|null $assigned_to_user_id
 * @property int $property_type_id
 * @property string|null $proposed_name
 * @property string|null $house_name
 * @property string|null $plot_name
 * @property string|null $goalhi
 * @property int $island_id
 * @property int|null $local_area_id
 * @property string|null $address_details
 * @property int $room_count
 * @property string|null $bathroom_count
 * @property string $furnished_status
 * @property string $target_monthly_rent
 * @property string $currency_code
 * @property string|null $owner_verified_phone
 * @property RegistrationStatus $status
 * @property Carbon|null $submitted_at
 * @property int|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 * @property string|null $rejection_reason
 * @property int|null $approved_property_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OwnerProfile $ownerProfile
 * @property-read Branch|null $branch
 * @property-read User|null $assignee
 * @property-read PropertyType $propertyType
 * @property-read Island $island
 * @property-read LocalArea|null $localArea
 * @property-read User|null $reviewer
 * @property-read Property|null $approvedProperty
 * @property-read Collection<int, PropertyRegistrationHistory> $history
 */
class PropertyRegistration extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'owner_profile_id',
        'branch_id',
        'assigned_to_user_id',
        'property_type_id',
        'proposed_name',
        'house_name',
        'plot_name',
        'goalhi',
        'island_id',
        'local_area_id',
        'address_details',
        'room_count',
        'bathroom_count',
        'furnished_status',
        'target_monthly_rent',
        'currency_code',
        'owner_verified_phone',
        'status',
        'submitted_at',
        'reviewed_by_user_id',
        'reviewed_at',
        'rejection_reason',
        'approved_property_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'owner_profile_id' => 'integer',
        'branch_id' => 'integer',
        'assigned_to_user_id' => 'integer',
        'property_type_id' => 'integer',
        'island_id' => 'integer',
        'local_area_id' => 'integer',
        'room_count' => 'integer',
        'bathroom_count' => 'decimal:1',
        'target_monthly_rent' => 'decimal:2',
        'currency_code' => 'string',
        'status' => RegistrationStatus::class,
        'submitted_at' => 'datetime',
        'reviewed_by_user_id' => 'integer',
        'reviewed_at' => 'datetime',
        'approved_property_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'assigned_to_user_id', 'reviewed_by_user_id', 'branch_id', 'proposed_name'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('property_registration');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * The submitting owner (composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<OwnerProfile, $this>
     */
    public function ownerProfile(): BelongsTo
    {
        return $this->belongsTo(OwnerProfile::class);
    }

    /**
     * The serving branch derived at submission (BR-20, staff-adjustable).
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The reviewing specialist.
     *
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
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
     * The staff member who recorded the last review decision.
     *
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * The property this registration converted into (UNIQUE — one
     * conversion per registration; composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<Property, $this>
     */
    public function approvedProperty(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'approved_property_id');
    }

    /**
     * @return HasMany<PropertyRegistrationHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(PropertyRegistrationHistory::class, 'registration_id');
    }

    // ── ST-01 helpers ───────────────────────────────────────────────────────

    /**
     * Whether moving to $target is legal under ST-01.
     */
    public function canTransitionTo(RegistrationStatus $target): bool
    {
        return in_array($target->value, RegistrationStatus::transitions()[$this->status->value] ?? [], true);
    }

    /**
     * Guard every lifecycle write: illegal transitions fail loudly BEFORE
     * any mutation happens (service layer maps this to a friendly 422).
     *
     * @throws InvalidRegistrationTransition
     */
    public function assertTransitionTo(RegistrationStatus $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw new InvalidRegistrationTransition(
                "A registration in status '{$this->status->value}' cannot move to '{$target->value}'.",
            );
        }
    }

    /**
     * @param  Builder<PropertyRegistration>  $query
     * @return Builder<PropertyRegistration>
     */
    public function scopeStatus(Builder $query, RegistrationStatus|string $status): Builder
    {
        return $query->where('status', $status instanceof RegistrationStatus ? $status->value : $status);
    }
}
