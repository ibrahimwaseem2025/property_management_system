<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Models;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * MaintenanceStatusHistory — the append-only ST-07 walk, one row per
 * status move, written exclusively by MaintenanceLifecycle. Rows cascade
 * with their request; created_at only (the R6 lease_status_history
 * pattern).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $maintenance_request_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int|null $changed_by_user_id
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property-read MaintenanceRequest $request
 */
class MaintenanceStatusHistory extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** Append-only: there is no "last edited" moment. */
    public const UPDATED_AT = null;

    protected $table = 'maintenance_status_history';

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'maintenance_request_id',
        'old_status',
        'new_status',
        'changed_by_user_id',
        'reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'maintenance_request_id' => 'integer',
        'old_status' => 'string',
        'new_status' => 'string',
        'changed_by_user_id' => 'integer',
        'reason' => 'string',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /** @return BelongsTo<MaintenanceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class, 'maintenance_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
