<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Models;

use App\Domains\Maintenance\Enums\MaintenanceUpdateVisibility;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * MaintenanceUpdate — one row of the BR-82 timeline: `public` (owner and
 * client readable) or `internal` (staff only — it must NEVER surface in a
 * portal payload). The timeline is PRESERVED (UC-17): rows are
 * append-only — created_at only, and updating or deleting throws.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $maintenance_request_id
 * @property int $author_user_id
 * @property MaintenanceUpdateVisibility $visibility
 * @property string|null $from_status
 * @property string|null $to_status
 * @property string $body
 * @property Carbon|null $created_at
 * @property-read MaintenanceRequest $request
 * @property-read User $author
 */
class MaintenanceUpdate extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** Append-only timeline: there is no "last edited" moment. */
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'maintenance_request_id',
        'author_user_id',
        'visibility',
        'from_status',
        'to_status',
        'body',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'maintenance_request_id' => 'integer',
        'author_user_id' => 'integer',
        'visibility' => MaintenanceUpdateVisibility::class,
        'from_status' => 'string',
        'to_status' => 'string',
        'body' => 'string',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    protected static function booted(): void
    {
        // The UC-17 timeline-preservation contract: the row is written once.
        static::updating(function (self $update): void {
            throw new RuntimeException('A maintenance update is append-only and cannot be edited.');
        });

        static::deleting(function (self $update): void {
            throw new RuntimeException('A maintenance update is append-only and cannot be deleted.');
        });
    }

    /** @return BelongsTo<MaintenanceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class, 'maintenance_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * BR-82 at the query level: staff see everything; owner/client
     * audiences only ever see `public` rows — no service can accidentally
     * leak an internal note because the filter is IN the query.
     */
    public function scopeVisibleTo(Builder $query, string $audience): Builder
    {
        if ($audience === 'staff') {
            return $query;
        }

        return $query->where('visibility', MaintenanceUpdateVisibility::Public->value);
    }
}
