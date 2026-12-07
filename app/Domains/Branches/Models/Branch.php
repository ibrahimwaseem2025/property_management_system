<?php

declare(strict_types=1);

namespace App\Domains\Branches\Models;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Branch — one physical office of the housing organisation (Malé, Hulhumalé,
 * Villingili …), the Phase 1 "organisational foundation" entity.
 *
 * A workspace-scoped lean module (no file ownership, like EquipmentCategory):
 * every branch belongs to exactly one workspace via `workspace_id` +
 * BelongsToWorkspace, staff attach through the `branch_user` pivot, and an
 * optional single manager is flagged on the row (branches.manager_id → users).
 *
 * Lifecycle: `is_active` (archive / activate) is the normal path; hard delete
 * cascades the pivot. There is deliberately no SoftDeletes — branches are
 * organisational metadata, and the phase tables that later point at branches
 * will pick their own null / cascade behaviour.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property string $slug
 * @property string|null $address
 * @property bool $is_active
 * @property int|null $manager_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User|null $manager
 * @property-read Collection<int, User> $users
 */
class Branch extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'name',
        'slug',
        'address',
        'is_active',
        'manager_id',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'is_active' => 'boolean',
        'manager_id' => 'integer',
    ];

    /**
     * Pinned to the central connection — branches live alongside their
     * workspace in the one shared database.
     */
    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'slug', 'address', 'is_active', 'manager_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('branch');
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'workspace_id');
    }

    /**
     * Staff assigned to this branch via the `branch_user` pivot. Every member
     * is (by controller invariant) a member of the branch's workspace.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'branch_user', 'branch_id', 'user_id')
            ->withTimestamps();
    }

    /**
     * The optional branch manager. The controller keeps the invariant
     * "manager ⇒ assigned staff": setting a manager who isn't on the pivot
     * attaches them first; clearing the manager keeps them as staff.
     *
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * Active (non-archived) branches only.
     *
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
