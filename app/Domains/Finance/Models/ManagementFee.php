<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Finance\Enums\ManagementFeeStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Property\Enums\AgreementFeeType;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ManagementFee — the per-period fee row (BR-75). The agreement's rule is
 * SNAPSHOTTED at calculation time (rate_type + rate_snapshot or
 * fixed_amount_snapshot, plus the agreement reference) — a later
 * agreement change never rewrites earned history. One ACTIVE row per
 * (lease, period) — the partial unique index referees; voided rows are
 * the recompute trail.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $lease_id
 * @property int|null $property_management_agreement_id
 * @property string|null $agreement_reference
 * @property AgreementFeeType|null $rate_type
 * @property string|null $rate_snapshot
 * @property string|null $fixed_amount_snapshot
 * @property Carbon $period_month
 * @property string $computed_amount
 * @property ManagementFeeStatus $status
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property int $calculated_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lease $lease
 * @property-read PropertyManagementAgreement|null $agreement
 * @property-read User $calculatedBy
 */
class ManagementFee extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'lease_id',
        'property_management_agreement_id',
        'agreement_reference',
        'rate_type',
        'rate_snapshot',
        'fixed_amount_snapshot',
        'period_month',
        'computed_amount',
        'status',
        'voided_at',
        'void_reason',
        'calculated_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'lease_id' => 'integer',
        'property_management_agreement_id' => 'integer',
        'rate_type' => AgreementFeeType::class,
        'rate_snapshot' => 'decimal:2',
        'fixed_amount_snapshot' => 'decimal:2',
        'period_month' => 'date',
        'computed_amount' => 'decimal:2',
        'status' => ManagementFeeStatus::class,
        'voided_at' => 'datetime',
        'calculated_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class, 'lease_id');
    }

    /**
     * @return BelongsTo<PropertyManagementAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(PropertyManagementAgreement::class, 'property_management_agreement_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function calculatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by_user_id');
    }
}
