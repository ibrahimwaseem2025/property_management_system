<?php

declare(strict_types=1);

namespace App\Domains\Leases\Models;

use App\Domains\Files\Models\FileItem;
use App\Domains\Leases\Enums\LeaseDocumentType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * LeaseDocument — a versioned contractual record (Phase R6, FINAL-INTEGRATED-
 * SCHEMA §2.7.4). Sequential versions from 1; the terms snapshot and the
 * SHA-256 hash freeze at generation. A version that carries at least one
 * signature (or is_final) is IMMUTABLE — the model guard refuses any
 * rewrite of its content columns; a terms change is always a new version
 * (BR-55).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $lease_id
 * @property int $document_version
 * @property LeaseDocumentType $document_type
 * @property array<string, mixed>|null $terms_snapshot
 * @property int|null $file_item_id
 * @property string|null $document_hash
 * @property bool $is_final
 * @property Carbon|null $generated_at
 * @property int $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lease $lease
 * @property-read FileItem|null $fileItem
 * @property-read User $creator
 * @property-read Collection<int, LeaseSignature> $signatures
 */
class LeaseDocument extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'lease_id',
        'document_version',
        'document_type',
        'terms_snapshot',
        'file_item_id',
        'document_hash',
        'is_final',
        'generated_at',
        'created_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'lease_id' => 'integer',
        'document_version' => 'integer',
        'document_type' => LeaseDocumentType::class,
        'terms_snapshot' => 'array',
        'file_item_id' => 'integer',
        'is_final' => 'boolean',
        'generated_at' => 'datetime',
        'created_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    protected static function booted(): void
    {
        // A version that carries at least one signature is frozen (§2.7.4):
        // content columns become immutable, the row is kept forever.
        static::updating(function (LeaseDocument $document): void {
            $frozen = $document->is_final || $document->signatures()->exists();

            if (! $frozen) {
                return;
            }

            if ($document->isDirty(['terms_snapshot', 'document_hash', 'file_item_id', 'document_version', 'document_type'])) {
                throw new RuntimeException(
                    "Document v{$document->document_version} of lease #{$document->lease_id} carries signatures; it is immutable (BR-55).",
                );
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['is_final', 'file_item_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('lease_document');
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
     * @return BelongsTo<FileItem, $this>
     */
    public function fileItem(): BelongsTo
    {
        return $this->belongsTo(FileItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<LeaseSignature, $this>
     */
    public function signatures(): HasMany
    {
        return $this->hasMany(LeaseSignature::class, 'lease_document_id');
    }

    // ── Integrity surface ───────────────────────────────────────────────────

    /**
     * Verify the stored bytes against the recorded SHA-256 hash (the
     * integrity surface — tampered storage does NOT change the hash, so a
     * mismatch is detectable). A document without a file or hash can only
     * fail closed.
     */
    public function verifyIntegrity(?string $expectedHash = null): bool
    {
        $hash = $expectedHash ?? $this->document_hash;

        if ($hash === null || $this->file_item_id === null) {
            return false;
        }

        $media = $this->fileItem()->first()?->getFirstMedia('file');

        if ($media === null || ! is_file($media->getPath())) {
            return false;
        }

        return hash('sha256', (string) file_get_contents($media->getPath())) === $hash;
    }
}
