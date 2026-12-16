<?php

declare(strict_types=1);

namespace App\Domains\Leases\Models;

use App\Domains\Files\Models\FileItem;
use App\Domains\Leases\Enums\LeaseSignatureMethod;
use App\Domains\Leases\Enums\LeaseSignatureStatus;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * LeaseSignature — the dual-signature evidence row (Phase R6, FINAL-
 * INTEGRATED-SCHEMA §2.7.5). Created as a `pending` placeholder per role
 * when the document is generated (UNIQUE(lease_document_id, signer_role));
 * flips to signed/declined/voided — NEVER deleted.
 *
 * Write-path lockdown: `status`, `signed_at` and the evidence columns are
 * NOT mass-assignable — SignatureService owns every flip.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $lease_id
 * @property int $lease_document_id
 * @property int $signer_user_id
 * @property int|null $owner_profile_id
 * @property int|null $client_profile_id
 * @property string $signer_role
 * @property LeaseSignatureMethod|null $signature_method
 * @property string|null $typed_name
 * @property int|null $signature_file_item_id
 * @property string|null $signature_reference
 * @property string|null $document_hash_at_signing
 * @property LeaseSignatureStatus $status
 * @property Carbon|null $signed_at
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $consent_text_version
 * @property string|null $decline_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lease $lease
 * @property-read LeaseDocument $document
 * @property-read User $signer
 * @property-read OwnerProfile|null $ownerProfile
 * @property-read ClientProfile|null $clientProfile
 */
class LeaseSignature extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'lease_id',
        'lease_document_id',
        'signer_user_id',
        'owner_profile_id',
        'client_profile_id',
        'signer_role',
        'signature_reference',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'lease_id' => 'integer',
        'lease_document_id' => 'integer',
        'signer_user_id' => 'integer',
        'owner_profile_id' => 'integer',
        'client_profile_id' => 'integer',
        'signature_method' => LeaseSignatureMethod::class,
        'status' => LeaseSignatureStatus::class,
        'signed_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'signature_method'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('lease_signature');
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
     * @return BelongsTo<LeaseDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(LeaseDocument::class, 'lease_document_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signer_user_id');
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

    /**
     * @return BelongsTo<FileItem, $this>
     */
    public function signatureFileItem(): BelongsTo
    {
        return $this->belongsTo(FileItem::class, 'signature_file_item_id');
    }

    // ── Scopes ──────────────────────────────────────────────────────────────

    /**
     * @param  Builder<LeaseSignature>  $query
     * @return Builder<LeaseSignature>
     */
    public function scopeRole(Builder $query, string $role): Builder
    {
        return $query->where('signer_role', $role);
    }
}
