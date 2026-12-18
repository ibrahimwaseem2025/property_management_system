<?php

declare(strict_types=1);

namespace App\Domains\Leases\Models;

use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * LeaseStatusHistory — the append-only ST-05 walk of a lease (§2.7.2).
 * Written exclusively by LeaseLifecycle; created_at only, rows cascade
 * with their lease.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $lease_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int|null $changed_by_user_id
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property-read Lease $lease
 * @property-read User|null $changer
 */
class LeaseStatusHistory extends Model
{
    /** The approved table name (singular "history", not the guessed plural). */
    protected $table = 'lease_status_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'lease_id',
        'old_status',
        'new_status',
        'changed_by_user_id',
        'reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'lease_id' => 'integer',
        'changed_by_user_id' => 'integer',
        'created_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /**
     * Chronological walk of one lease.
     *
     * @param  Builder<LeaseStatusHistory>  $query
     * @return Builder<LeaseStatusHistory>
     */
    public function scopeChronological(Builder $query): Builder
    {
        return $query->orderBy('created_at')->orderBy('id');
    }
}
