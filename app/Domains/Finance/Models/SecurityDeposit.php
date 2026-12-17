<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Leases\Models\Lease;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * SecurityDeposit — the per-lease deposit LIABILITY (BR-74). The
 * container row is created by R6's activation seam (UNIQUE per lease,
 * zeroed, in the lease currency); the movements live in
 * deposit_transactions and DepositService keeps the cached totals equal
 * to Σ movements — asserted inside every writing transaction.
 *
 * balance = total_deposited − total_deducted − total_refunded, always ≥ 0.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $lease_id
 * @property string $currency_code
 * @property string $total_deposited
 * @property string $total_deducted
 * @property string $total_refunded
 * @property string $balance
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lease $lease
 * @property-read Collection<int, DepositTransaction> $transactions
 */
class SecurityDeposit extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'lease_id',
        'currency_code',
        'total_deposited',
        'total_deducted',
        'total_refunded',
        'balance',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'lease_id' => 'integer',
        'currency_code' => 'string',
        'total_deposited' => 'decimal:2',
        'total_deducted' => 'decimal:2',
        'total_refunded' => 'decimal:2',
        'balance' => 'decimal:2',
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
     * @return HasMany<DepositTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(DepositTransaction::class, 'security_deposit_id');
    }
}
