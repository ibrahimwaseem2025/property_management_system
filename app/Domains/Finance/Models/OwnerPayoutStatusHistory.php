<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * OwnerPayoutStatusHistory — the append-only walk of a payout (calculated
 * → approved → paid; void corrections). The R3/R6 restrictive
 * audit-history pattern: written exclusively by PayoutCalculator,
 * created_at only, rows cascade with their payout.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $owner_payout_id
 * @property string|null $from_status
 * @property string $to_status
 * @property int $actor_id
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property-read OwnerPayout $payout
 * @property-read User $actor
 */
class OwnerPayoutStatusHistory extends Model
{
    use BelongsToWorkspace;

    /** The approved table name (singular "history", not the guessed plural). */
    protected $table = 'owner_payout_status_history';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'owner_payout_id',
        'from_status',
        'to_status',
        'actor_id',
        'reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'owner_payout_id' => 'integer',
        'actor_id' => 'integer',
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
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Chronological walk of one payout.
     *
     * @param  Builder<OwnerPayoutStatusHistory>  $query
     * @return Builder<OwnerPayoutStatusHistory>
     */
    public function scopeChronological(Builder $query): Builder
    {
        return $query->orderBy('created_at')->orderBy('id');
    }
}
