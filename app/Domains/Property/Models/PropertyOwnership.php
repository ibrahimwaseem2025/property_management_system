<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\OwnershipVerificationStatus;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * PropertyOwnership — the authoritative dated ownership record and history
 * (Phase R2, FINAL-INTEGRATED-SCHEMA §2.3.5), multi-owner capable. There is
 * no owner column on properties: THIS table is the truth, valid_from →
 * valid_until (NULL = current). Superseded rows are closed (valid_until
 * stamped), never deleted — the history rule keeps them forever.
 *
 * Percentage bounds (0 < p ≤ 100 when supplied) are enforced at the
 * database level (PostgreSQL CHECKs / SQLite triggers) AND validated here;
 * the per-property active-share sum ≤ 100 % is a service invariant.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $property_id
 * @property int $owner_profile_id
 * @property string|null $ownership_percentage
 * @property Carbon $valid_from
 * @property Carbon|null $valid_until
 * @property string|null $ownership_reference
 * @property OwnershipVerificationStatus $verification_status
 * @property int $recorded_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Property $property
 * @property-read OwnerProfile $ownerProfile
 * @property-read User $recorder
 */
class PropertyOwnership extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'property_id',
        'owner_profile_id',
        'ownership_percentage',
        'valid_from',
        'valid_until',
        'ownership_reference',
        'verification_status',
        'recorded_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'property_id' => 'integer',
        'owner_profile_id' => 'integer',
        'ownership_percentage' => 'decimal:2',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'verification_status' => OwnershipVerificationStatus::class,
        'recorded_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['owner_profile_id', 'ownership_percentage', 'valid_from', 'valid_until', 'verification_status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('property_ownership');
    }

    /**
     * The owned property (composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * The owning profile (composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<OwnerProfile, $this>
     */
    public function ownerProfile(): BelongsTo
    {
        return $this->belongsTo(OwnerProfile::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * Whether this row currently confers ownership (valid_until NULL, or an
     * end date still ahead of today).
     */
    public function isCurrent(): bool
    {
        return $this->valid_until === null || $this->valid_until->isFuture() || $this->valid_until->isToday();
    }
}
