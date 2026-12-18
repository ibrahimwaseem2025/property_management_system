<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Models;

use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ApplicationStatusHistory — the append-only ST-03 walk of a rental
 * application (§2.5.6). Written by ApplicationLifecycle (and by the lease
 * service's R6 conversion / not-selected stamps through the same service);
 * created_at only, rows cascade with their application.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $application_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int|null $changed_by_user_id
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property-read RentalApplication $application
 * @property-read User|null $changer
 */
class ApplicationStatusHistory extends Model
{
    /** The approved table name (singular "history", not the guessed plural). */
    protected $table = 'application_status_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'application_id',
        'old_status',
        'new_status',
        'changed_by_user_id',
        'reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'application_id' => 'integer',
        'changed_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<RentalApplication, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(RentalApplication::class, 'application_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /**
     * Chronological walk of one application.
     *
     * @param  Builder<ApplicationStatusHistory>  $query
     * @return Builder<ApplicationStatusHistory>
     */
    public function scopeChronological(Builder $query): Builder
    {
        return $query->orderBy('created_at')->orderBy('id');
    }
}
