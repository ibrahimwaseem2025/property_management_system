<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\AgreementFeeType;
use App\Domains\Property\Enums\AgreementStatus;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * PropertyManagementAgreement — the mandate under which the company manages
 * a property (Phase R2, FINAL-INTEGRATED-SCHEMA §2.3.6), and the FEE-RULE
 * SOURCE the R7 management_fees must honour. Per U5 there is no universal
 * commission: fee_type + fee_value are captured per agreement (percentage
 * or fixed monthly amount) and snapshotted at fee-calculation time.
 *
 * Effective ranges for one property must not overlap — the writing paths
 * call Property::assertNoAgreementOverlap before persisting; starting a new
 * active mandate expires the previous one.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $property_id
 * @property int $owner_profile_id
 * @property string $agreement_reference
 * @property AgreementStatus $status
 * @property Carbon $effective_from
 * @property Carbon|null $effective_until
 * @property string|null $management_scope
 * @property AgreementFeeType|null $fee_type
 * @property string|null $fee_value
 * @property Carbon|null $signed_at
 * @property int $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Property $property
 * @property-read OwnerProfile $ownerProfile
 * @property-read User $creator
 */
class PropertyManagementAgreement extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'property_id',
        'owner_profile_id',
        'agreement_reference',
        'status',
        'effective_from',
        'effective_until',
        'management_scope',
        'fee_type',
        'fee_value',
        'signed_at',
        'created_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'property_id' => 'integer',
        'owner_profile_id' => 'integer',
        'status' => AgreementStatus::class,
        'effective_from' => 'date',
        'effective_until' => 'date',
        'fee_type' => AgreementFeeType::class,
        'fee_value' => 'decimal:2',
        'signed_at' => 'datetime',
        'created_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'effective_from', 'effective_until', 'fee_type', 'fee_value', 'owner_profile_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('management_agreement');
    }

    /**
     * The managed property (composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * The mandating owner (composite workspace-safe FK, RESTRICT).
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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * The active, fee-authoritative mandate.
     */
    public function isActive(): bool
    {
        return $this->status === AgreementStatus::Active;
    }
}
