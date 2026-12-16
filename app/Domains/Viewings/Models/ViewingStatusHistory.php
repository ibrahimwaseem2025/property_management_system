<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Models;

use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ViewingStatusHistory — the append-only ST-04 walk of a viewing (§2.6.2).
 * Written exclusively by ViewingLifecycle; created_at only, rows cascade
 * with their viewing.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $viewing_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int|null $changed_by_user_id
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property-read Viewing $viewing
 * @property-read User|null $changer
 */
class ViewingStatusHistory extends Model
{
    /** The approved table name (singular "history", not the guessed plural). */
    protected $table = 'viewing_status_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'viewing_id',
        'old_status',
        'new_status',
        'changed_by_user_id',
        'reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'viewing_id' => 'integer',
        'changed_by_user_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<Viewing, $this>
     */
    public function viewing(): BelongsTo
    {
        return $this->belongsTo(Viewing::class, 'viewing_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /**
     * Chronological walk of one viewing.
     *
     * @param  Builder<ViewingStatusHistory>  $query
     * @return Builder<ViewingStatusHistory>
     */
    public function scopeChronological(Builder $query): Builder
    {
        return $query->orderBy('created_at')->orderBy('id');
    }
}
