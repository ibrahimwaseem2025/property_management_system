<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * DepositTransaction — one movement of the deposit liability ledger
 * (BR-74, §17.5.6): `deposit` grows what we hold, `deduction` shrinks it
 * (mandatory reason + actor, DB-CHECKed), `refund` only leaves with
 * Branch Manager approval (the approval lives in DepositService — the row
 * is the evidence). Written exclusively by DepositService; created_at
 * only.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $security_deposit_id
 * @property DepositTransactionType $type
 * @property string $amount
 * @property string|null $reason
 * @property int $actor_id
 * @property string|null $reference
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 * @property-read SecurityDeposit $deposit
 * @property-read User $actor
 */
class DepositTransaction extends Model
{
    use BelongsToWorkspace;

    /** The approved table name (singular "transactions" is the guess). */
    protected $table = 'deposit_transactions';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'security_deposit_id',
        'type',
        'amount',
        'reason',
        'actor_id',
        'reference',
        'occurred_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'security_deposit_id' => 'integer',
        'type' => DepositTransactionType::class,
        'amount' => 'decimal:2',
        'actor_id' => 'integer',
        'occurred_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<SecurityDeposit, $this>
     */
    public function deposit(): BelongsTo
    {
        return $this->belongsTo(SecurityDeposit::class, 'security_deposit_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
