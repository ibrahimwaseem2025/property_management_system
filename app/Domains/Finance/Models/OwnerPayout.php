<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Files\Contracts\FileOwner;
use App\Domains\Files\Models\Concerns\HasFiles;
use App\Domains\Files\Models\FileItem;
use App\Domains\Finance\Enums\PayoutStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * OwnerPayout — the monthly owner settlement for one lease (BR-75,
 * BR-77, AR-13). The header arithmetic (gross − fees = net) is asserted
 * against Σ items inside PayoutCalculator's transaction. The state walk
 * (calculated → approved → paid; void from calculated/approved) is
 * stamped by PayoutCalculator and mirrored into owner_payout_status_history.
 *
 * FileOwner (morph alias `owner_payout`) — the AR-13 statement PDF rides
 * the kit file system: owners may READ their statement, staff with the
 * payout approval permission may manage it.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $branch_id
 * @property int $owner_profile_id
 * @property int $lease_id
 * @property Carbon $period_month
 * @property string $gross_rent
 * @property string $fees_total
 * @property string $net_amount
 * @property PayoutStatus $status
 * @property string|null $payout_reference
 * @property int $calculated_by_user_id
 * @property int|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property Carbon|null $paid_at
 * @property int|null $statement_file_item_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OwnerProfile $ownerProfile
 * @property-read Branch $branch
 * @property-read Lease $lease
 * @property-read User $calculatedBy
 * @property-read User|null $approvedBy
 * @property-read FileItem|null $statementFileItem
 * @property-read Collection<int, OwnerPayoutItem> $items
 * @property-read Collection<int, OwnerPayoutStatusHistory> $statusHistory
 */
class OwnerPayout extends Model implements FileOwner
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasFiles;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'branch_id',
        'owner_profile_id',
        'lease_id',
        'period_month',
        'gross_rent',
        'fees_total',
        'net_amount',
        'status',
        'payout_reference',
        'calculated_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'paid_at',
        'statement_file_item_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'branch_id' => 'integer',
        'owner_profile_id' => 'integer',
        'lease_id' => 'integer',
        'period_month' => 'date',
        'gross_rent' => 'decimal:2',
        'fees_total' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'status' => PayoutStatus::class,
        'calculated_by_user_id' => 'integer',
        'approved_by_user_id' => 'integer',
        'approved_at' => 'datetime',
        'paid_at' => 'date',
        'statement_file_item_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<OwnerProfile, $this>
     */
    public function ownerProfile(): BelongsTo
    {
        return $this->belongsTo(OwnerProfile::class, 'owner_profile_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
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
    public function calculatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * @return BelongsTo<FileItem, $this>
     */
    public function statementFileItem(): BelongsTo
    {
        return $this->belongsTo(FileItem::class, 'statement_file_item_id');
    }

    /**
     * @return HasMany<OwnerPayoutItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OwnerPayoutItem::class, 'owner_payout_id');
    }

    /**
     * @return HasMany<OwnerPayoutStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OwnerPayoutStatusHistory::class, 'owner_payout_id');
    }

    /**
     * Branch-scoped staff visibility (BR-77): payouts of the branches the
     * user is assigned to, inside their workspace. The semantics are
     * reconciled with `BranchAccess::branchIdsFor` (UD-01, see `00` §3):
     * a platform super admin and the workspace `Admin` role are
     * UNRESTRICTED (no branch clause), and restricted staff get the
     * deny-by-default allow-list (an empty assignment sees nothing).
     *
     * @param  Builder<OwnerPayout>  $query
     * @return Builder<OwnerPayout>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $workspaceId = app(WorkspaceContext::class)->id();
        $branchAccess = app(BranchAccess::class);

        $branchIds = $workspaceId !== null
            ? $branchAccess->branchIdsFor($user, $workspaceId)
            : ($branchAccess->isUnrestricted($user) ? null : $user->branches()->pluck('branches.id')->all());

        if ($branchIds === null) {
            return $query;
        }

        // An empty allow-list must match nothing (deny-by-default).
        return $query->whereIn('branch_id', $branchIds);
    }

    // ── FileOwner (the AR-13 statement tree) ────────────────────────────────

    public function canManageFiles(User $user, ?Workspace $workspace = null): bool
    {
        if ($user->isSuperAdmin() || $user->can('approve payouts')) {
            $workspace ??= app(WorkspaceContext::class)->current();

            return $workspace === null || (int) $this->workspace_id === (int) $workspace->id;
        }

        return false;
    }

    public function canViewFiles(User $user, ?Workspace $workspace = null): bool
    {
        if ($this->canManageFiles($user, $workspace)) {
            return true;
        }

        // The payout's own owner may always read their statement (BR-77).
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null
            && (int) $this->workspace_id === (int) $workspace->id
            && OwnerProfile::query()
                ->where('workspace_id', $this->workspace_id)
                ->where('user_id', $user->id)
                ->whereKey($this->owner_profile_id)
                ->exists();
    }
}
