<?php

declare(strict_types=1);

namespace App\Domains\Leases\Models;

use App\Domains\Leases\Enums\LeasePartyRole;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * LeaseParty — an additional contractual party beside the principal pair
 * (Phase R6, FINAL-INTEGRATED-SCHEMA §2.7.3): co-tenants, guarantors,
 * co-owners. EXACTLY ONE of the two profile FKs is set — the model guard +
 * the CHECK constraint (identical on both engines).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $lease_id
 * @property int|null $owner_profile_id
 * @property int|null $client_profile_id
 * @property LeasePartyRole $party_role
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lease $lease
 * @property-read OwnerProfile|null $ownerProfile
 * @property-read ClientProfile|null $clientProfile
 */
class LeaseParty extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'lease_id',
        'owner_profile_id',
        'client_profile_id',
        'party_role',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'lease_id' => 'integer',
        'owner_profile_id' => 'integer',
        'client_profile_id' => 'integer',
        'party_role' => LeasePartyRole::class,
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    protected static function booted(): void
    {
        static::creating(function (LeaseParty $party): void {
            $party->assertExactlyOneProfile();
        });

        static::updating(function (LeaseParty $party): void {
            $party->assertExactlyOneProfile();
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['party_role', 'owner_profile_id', 'client_profile_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('lease_party');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class, 'lease_id');
    }

    /**
     * @return BelongsTo<OwnerProfile, $this>
     */
    public function ownerProfile(): BelongsTo
    {
        return $this->belongsTo(OwnerProfile::class);
    }

    /**
     * @return BelongsTo<ClientProfile, $this>
     */
    public function clientProfile(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class);
    }

    // ── The exactly-one-of guard ────────────────────────────────────────────

    /**
     * The §2.7.3 invariant, enforced at the model boundary (the CHECK
     * constraint backs it at the engine level — the raw-insert tests prove
     * both).
     *
     * @throws ValidationException when both or neither profile is set
     */
    public function assertExactlyOneProfile(): void
    {
        $ownerSet = $this->owner_profile_id !== null;
        $clientSet = $this->client_profile_id !== null;

        if ($ownerSet === $clientSet) {
            throw ValidationException::withMessages([
                'party' => __('leases.party.exactly_one_profile'),
            ]);
        }
    }

    // ── Scopes ──────────────────────────────────────────────────────────────

    /**
     * @param  Builder<LeaseParty>  $query
     * @return Builder<LeaseParty>
     */
    public function scopeRole(Builder $query, LeasePartyRole|string $role): Builder
    {
        return $query->where('party_role', $role instanceof LeasePartyRole ? $role->value : $role);
    }
}
