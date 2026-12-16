<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Models;

use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * InquiryStatusHistory — the append-only walk of a client inquiry
 * (§2.5.2). Written exclusively by InquiryLifecycle; created_at only
 * (UPDATED_AT disabled), rows cascade with their inquiry. A NULL actor is
 * a system row (future portal intake flows).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $inquiry_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int|null $changed_by_user_id
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property-read ClientInquiry $inquiry
 * @property-read User|null $changer
 */
class InquiryStatusHistory extends Model
{
    /** The approved table name (singular "history", not the guessed plural). */
    protected $table = 'inquiry_status_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'inquiry_id',
        'old_status',
        'new_status',
        'changed_by_user_id',
        'reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'inquiry_id' => 'integer',
        'changed_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<ClientInquiry, $this>
     */
    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(ClientInquiry::class, 'inquiry_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /**
     * Chronological walk of one inquiry.
     *
     * @param  Builder<InquiryStatusHistory>  $query
     * @return Builder<InquiryStatusHistory>
     */
    public function scopeChronological(Builder $query): Builder
    {
        return $query->orderBy('created_at')->orderBy('id');
    }
}
