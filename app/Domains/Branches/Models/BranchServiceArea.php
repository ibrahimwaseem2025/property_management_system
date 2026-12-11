<?php

declare(strict_types=1);

namespace App\Domains\Branches\Models;

use App\Domains\Geography\Models\Island;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * BranchServiceArea — branch location coverage (master blueprint §2.5): the
 * configurable mapping "which islands does each operational branch cover".
 * Later phases resolve the right branch for a property location from this
 * table instead of hardcoding geography into the application.
 *
 * Workspace-owned (`workspace_id` + BelongsToWorkspace) and workspace-safe at
 * the DATABASE level: the composite FK (workspace_id, branch_id) →
 * branches(workspace_id, id) makes a coverage row pointing at another
 * workspace's branch physically impossible. Uniqueness is one row per
 * (workspace, branch, island); deleting the branch, island or workspace
 * cascades the row.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $branch_id
 * @property int $island_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property-read Island $island
 */
class BranchServiceArea extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'branch_id',
        'island_id',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'branch_id' => 'integer',
        'island_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['branch_id', 'island_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('branch_service_area');
    }

    /**
     * The covered branch — guaranteed (composite FK) to belong to the same
     * workspace as this row.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * The covered island.
     *
     * @return BelongsTo<Island, $this>
     */
    public function island(): BelongsTo
    {
        return $this->belongsTo(Island::class, 'island_id');
    }
}
