<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Finance\Enums\PaymentAllocationStatus;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * PaymentAllocation — which slice of which receipt settles which schedule
 * row. A pure child of its payment (cascade), RESTRICT to the schedule.
 * Reversal is SOFT: the row flips to `reversed` with its actor and the
 * moment and stays as the audit trail — nothing here is ever deleted by
 * the application.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $payment_id
 * @property int|null $rent_schedule_id
 * @property string $amount
 * @property PaymentAllocationStatus $status
 * @property Carbon|null $reversed_at
 * @property int|null $reversed_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Payment $payment
 * @property-read RentSchedule|null $schedule
 * @property-read User|null $reversedBy
 */
class PaymentAllocation extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'payment_id',
        'rent_schedule_id',
        'amount',
        'status',
        'reversed_at',
        'reversed_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'payment_id' => 'integer',
        'rent_schedule_id' => 'integer',
        'amount' => 'decimal:2',
        'status' => PaymentAllocationStatus::class,
        'reversed_at' => 'datetime',
        'reversed_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /**
     * @return BelongsTo<RentSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(RentSchedule::class, 'rent_schedule_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }
}
