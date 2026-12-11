<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Models;

use App\Domains\Branches\Models\Branch;
use App\Domains\Profiles\Enums\OwnerProfileStatus;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * OwnerProfile — a Property Owner's workspace-scoped record (Phase R1,
 * implements AD-02/03/05/07). One profile per user per workspace
 * (UNIQUE(workspace_id, user_id) — a user may own property in several
 * workspaces); the identity document lives in the encrypted identity
 * registry the profile references; payout details are encrypted casts.
 *
 * Lifecycle: pending → (verify) → active → (suspend) → suspended, through
 * ProfileLifecycle only. Soft delete (AD-07): trashed profiles disappear
 * from every surface and cannot start submissions; referenced rows keep
 * working (RESTRICT). Erasure is the separate controlled workflow.
 *
 * Sensitive columns (payout details) must never be logged and only leave
 * the backend inside the controller's dedicated `sensitive` payload for
 * permitted viewers; the identity document's number travels through
 * IdentityRegistry (masked accessor / audited reveal).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property int|null $branch_id
 * @property int|null $identity_registry_id
 * @property OwnerProfileStatus $status
 * @property string|null $phone
 * @property string|null $alt_phone
 * @property string|null $address
 * @property string|null $island
 * @property Carbon|null $phone_verified_at
 * @property int|null $verified_by_user_id
 * @property Carbon|null $verified_at
 * @property string $payout_method
 * @property string|null $bank_name
 * @property string|null $bank_account_holder
 * @property string|null $bank_account_number encrypted at rest
 * @property string|null $payout_notes encrypted at rest
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User $user
 * @property-read Branch|null $branch
 * @property-read IdentityRegistry|null $identityRegistry
 * @property-read User|null $verifier
 */
class OwnerProfile extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'workspace_id',
        'user_id',
        'branch_id',
        'identity_registry_id',
        'status',
        'phone',
        'alt_phone',
        'address',
        'island',
        'phone_verified_at',
        'verified_by_user_id',
        'verified_at',
        'payout_method',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'payout_notes',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'user_id' => 'integer',
        'branch_id' => 'integer',
        'identity_registry_id' => 'integer',
        'status' => OwnerProfileStatus::class,
        'phone_verified_at' => 'datetime',
        'verified_by_user_id' => 'integer',
        'verified_at' => 'datetime',
        'payout_method' => 'string',
        'bank_account_number' => 'encrypted',
        'payout_notes' => 'encrypted',
        'deleted_at' => 'datetime',
    ];

    /**
     * Sensitive attribute names — excluded from activity logs. The identity
     * document is not in this list any more: it lives in the registry, and
     * neither the hash nor the ciphertext is ever logged there either.
     */
    public const SENSITIVE = [
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'payout_notes',
    ];

    /**
     * Pinned to the central connection — the profile lives beside its user
     * and workspace rows.
     */
    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * Audit trail for contact fields + lifecycle status only. Logging a
     * bank number into the activity log would create a second copy of
     * regulated data — the sensitive columns are deliberately absent.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['phone', 'alt_phone', 'address', 'island', 'status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('owner_profile');
    }

    /**
     * The person this profile belongs to.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * Registering / home branch (composite workspace-safe FK).
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The canonical identity document (composite workspace-safe FK).
     *
     * @return BelongsTo<IdentityRegistry, $this>
     */
    public function identityRegistry(): BelongsTo
    {
        return $this->belongsTo(IdentityRegistry::class);
    }

    /**
     * The staff member who verified this profile (action evidence —
     * SET NULL at the DB level per the approved spec).
     *
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    /**
     * Attach (or re-point) this profile at a registry row of the SAME
     * workspace — the composite FK makes anything else impossible.
     */
    public function linkIdentity(IdentityRegistry $registry): static
    {
        $this->forceFill(['identity_registry_id' => $registry->id])->save();

        return $this;
    }

    /**
     * Verified + in good standing — the gate property submissions (R2) and
     * payout release consume.
     */
    public function isActive(): bool
    {
        return $this->status === OwnerProfileStatus::Active;
    }
}
