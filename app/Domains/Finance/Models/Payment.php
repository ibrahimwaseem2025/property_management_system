<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Leases\Models\Lease;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Payment — one row of the APPEND-ONLY cash ledger (ADR-009 option B,
 * BR-71, NFR-D01). The row is written once (by Finance\PaymentRecorder or
 * Finance\DepositService) and then immutable: updating or deleting throws
 * at the model level, and the arch rules keep every other code path out of
 * the write lane. Corrections are NEW rows — a `reversal` pointing at its
 * parent via parent_payment_id, or a `refund` (deposit settlements write
 * both ledgers in one transaction).
 *
 * Receipt numbers come from the R2 workspace-sequence allocator
 * (SequenceType::Payment). Amounts are always positive; `type` carries the
 * direction (data-dictionary §7.2). External references de-duplicate per
 * method at the DB level (partial unique index).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $branch_id
 * @property int $lease_id
 * @property int $client_profile_id
 * @property string $receipt_number
 * @property PaymentType $type
 * @property string $amount
 * @property PaymentMethod $method
 * @property string|null $external_reference
 * @property Carbon $paid_at
 * @property int|null $parent_payment_id
 * @property int $recorded_by_user_id
 * @property int|null $proof_file_item_id
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property-read Lease $lease
 * @property-read ClientProfile $client
 * @property-read Branch $branch
 * @property-read User $recordedBy
 * @property-read Payment|null $parent
 * @property-read Collection<int, Payment> $reversals
 * @property-read Collection<int, PaymentAllocation> $allocations
 */
class Payment extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** Append-only ledger: there is no "last edited" moment. */
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'branch_id',
        'lease_id',
        'client_profile_id',
        'receipt_number',
        'type',
        'amount',
        'method',
        'external_reference',
        'paid_at',
        'parent_payment_id',
        'recorded_by_user_id',
        'proof_file_item_id',
        'notes',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'branch_id' => 'integer',
        'lease_id' => 'integer',
        'client_profile_id' => 'integer',
        'type' => PaymentType::class,
        'amount' => 'decimal:2',
        'method' => PaymentMethod::class,
        'paid_at' => 'date',
        'parent_payment_id' => 'integer',
        'recorded_by_user_id' => 'integer',
        'proof_file_item_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * The append-only builder: mass deletes are refused at the builder
     * level (model events do not fire for bulk statements).
     */
    public function newEloquentBuilder($query): PaymentBuilder
    {
        return new PaymentBuilder($query);
    }

    protected static function booted(): void
    {
        // NFR-D01 / BR-71 — the ledger is append-only. No code path may
        // update or delete a payment row; corrections ride reversal rows
        // created by PaymentRecorder.
        static::updating(function (Payment $payment): void {
            throw new RuntimeException('Payments are append-only (NFR-D01): corrections must be reversal rows.');
        });

        static::deleting(function (Payment $payment): void {
            throw new RuntimeException('Payments are append-only (NFR-D01): rows are never deleted.');
        });
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class, 'lease_id');
    }

    /**
     * @return BelongsTo<ClientProfile, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class, 'client_profile_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * The row this reversal/refund corrects.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'parent_payment_id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(Payment::class, 'parent_payment_id');
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'payment_id');
    }

    /**
     * Branch-scoped visibility for staff surfaces (BR-77): rows on
     * branches the user is assigned to, inside their workspace. The
     * semantics are reconciled with `BranchAccess::branchIdsFor` (UD-01,
     * see `00` §3): a platform super admin and the workspace `Admin` role
     * are UNRESTRICTED (no branch clause), and restricted staff get the
     * deny-by-default allow-list (an empty assignment sees nothing).
     * Workspace isolation rides the global scope.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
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
}
