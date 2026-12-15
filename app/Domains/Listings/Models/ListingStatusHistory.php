<?php

declare(strict_types=1);

namespace App\Domains\Listings\Models;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ListingStatusHistory — the append-only walk of a listing (Phase R3,
 * FINAL-INTEGRATED-SCHEMA §2.4.2). Written exclusively by ListingLifecycle
 * (and, later, the R4/R6 availability writers); rows cascade with their
 * listing. `old_status`/`new_status` carry the publication or availability
 * value; `changed_by_user_id` is NULL for scheduled system transitions
 * (expiry); `reason` travels the owner/staff explanation so the history is
 * self-contained. created_at only — history is never updated.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $listing_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int|null $changed_by_user_id
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property-read PropertyListing $listing
 * @property-read User|null $changer
 */
class ListingStatusHistory extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** The approved table name (singular "history", not the guessed plural). */
    protected $table = 'listing_status_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'listing_id',
        'old_status',
        'new_status',
        'changed_by_user_id',
        'reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'listing_id' => 'integer',
        'changed_by_user_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<PropertyListing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class, 'listing_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
