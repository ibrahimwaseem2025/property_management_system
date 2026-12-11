<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Models;

use App\Domains\Geography\Models\Country;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * IdentityRegistry — the canonical identity-document row per workspace
 * (AD-05). Owner AND client profiles reference it; the same person holding
 * both roles legitimately references the SAME row. Plaintext never rests
 * here; lookups go through IdentityVault::findOrCreate.
 *
 * Exposure rules: id_hash and id_number_encrypted are hidden from every
 * serialization; the decrypted number is a computed attribute, absent by
 * default — only the masked accessor is exposed. No soft delete (erasure is
 * the separate controlled AD-07 workflow).
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $document_type national_id | passport
 * @property string $id_number_encrypted
 * @property string $id_hash
 * @property int|null $issuing_country_id
 * @property Carbon|null $issued_at
 * @property Carbon|null $expires_at
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Country|null $issuingCountry
 * @property-read string $masked_number
 */
class IdentityRegistry extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** The registry's table name is deliberately singular (not pluralised). */
    protected $table = 'identity_registry';

    protected $fillable = [
        'workspace_id',
        'document_type',
        'id_number_encrypted',
        'id_hash',
        'issuing_country_id',
        'issued_at',
        'expires_at',
        'created_by_user_id',
    ];

    /** Hash + ciphertext never leave the backend through serialization. */
    protected $hidden = [
        'id_hash',
        'id_number_encrypted',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'issuing_country_id' => 'integer',
        'created_by_user_id' => 'integer',
        'issued_at' => 'date',
        'expires_at' => 'date',
    ];

    /**
     * Pinned to the central connection — lives beside its workspace row,
     * like Branch.
     */
    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * The masked display number (`A••••••45`) — the ONLY representation of
     * the document number that may leave the backend without the dedicated
     * sensitive-data permission. Computed attribute, exposed by default
     * (never contains usable document data).
     */
    public function getMaskedNumberAttribute(): string
    {
        $vault = app(IdentityVault::class);

        return $vault->mask($vault->decrypt($this->id_number_encrypted));
    }

    /**
     * The decrypted document number — magic attribute so callers may write
     * `$registry->id_number`. NOT in $appends: it never appears in any
     * serialization; the vault is the only reveal path and the controller
     * audits every reveal.
     */
    public function getIdNumberAttribute(): string
    {
        return app(IdentityVault::class)->decrypt($this->id_number_encrypted);
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function issuingCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'issuing_country_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Owner profiles referencing this identity.
     *
     * @return HasMany<OwnerProfile, $this>
     */
    public function ownerProfiles(): HasMany
    {
        return $this->hasMany(OwnerProfile::class);
    }

    /**
     * Client profiles referencing this identity.
     *
     * @return HasMany<ClientProfile, $this>
     */
    public function clientProfiles(): HasMany
    {
        return $this->hasMany(ClientProfile::class);
    }
}
