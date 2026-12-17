<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Finance\Enums\PayoutItemType;
use App\Domains\Leases\Models\Lease;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * OwnerPayoutItem — one statement line: which receipt (rent) or fee row
 * contributed what to the payout. `adjustment` is reserved for a later
 * workstream. Items only ever carry receipt references — the
 * anonymisation discipline (ADR-011) keeps tenant names out of the
 * owner-facing payload entirely.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $owner_payout_id
 * @property int $lease_id
 * @property int|null $payment_id
 * @property int|null $management_fee_id
 * @property PayoutItemType $item_type
 * @property string $amount
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property-read OwnerPayout $payout
 * @property-read Lease $lease
 * @property-read Payment|null $payment
 * @property-read ManagementFee|null $managementFee
 */
class OwnerPayoutItem extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'owner_payout_id',
        'lease_id',
        'payment_id',
        'management_fee_id',
        'item_type',
        'amount',
        'description',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'owner_payout_id' => 'integer',
        'lease_id' => 'integer',
        'payment_id' => 'integer',
        'management_fee_id' => 'integer',
        'item_type' => PayoutItemType::class,
        'amount' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<OwnerPayout, $this>
     */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(OwnerPayout::class, 'owner_payout_id');
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class, 'lease_id');
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /**
     * @return BelongsTo<ManagementFee, $this>
     */
    public function managementFee(): BelongsTo
    {
        return $this->belongsTo(ManagementFee::class, 'management_fee_id');
    }
}
