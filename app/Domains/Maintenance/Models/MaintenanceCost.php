<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Models;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * MaintenanceCost — one repair-invoice row against a request (Phase R8).
 * Recorded by a staff member; APPROVED by a different one (four-eyes at
 * the service level — MaintenanceLifecycle refuses self-approval). The
 * approval stamp is the immutability line: once approved, the row refuses
 * every update and delete at the model level — the owner-reimbursement
 * audit trail is never rewritten after sign-off.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $maintenance_request_id
 * @property int $recorded_by_user_id
 * @property string $amount
 * @property string $description
 * @property string|null $vendor
 * @property string|null $reference
 * @property int|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MaintenanceRequest $request
 * @property-read User $recordedBy
 * @property-read User|null $approvedBy
 */
class MaintenanceCost extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'maintenance_request_id',
        'recorded_by_user_id',
        'amount',
        'description',
        'vendor',
        'reference',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'maintenance_request_id' => 'integer',
        'recorded_by_user_id' => 'integer',
        'amount' => 'decimal:2',
        'description' => 'string',
        'vendor' => 'string',
        'reference' => 'string',
        'approved_by_user_id' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    protected static function booted(): void
    {
        // Approval is the immutability line: an approved cost is frozen.
        static::updating(function (self $cost): void {
            if ($cost->original['approved_at'] ?? null) {
                throw new RuntimeException('An approved maintenance cost is immutable and cannot be edited.');
            }
        });

        static::deleting(function (self $cost): void {
            if ($cost->approved_at !== null) {
                throw new RuntimeException('An approved maintenance cost is immutable and cannot be deleted.');
            }
        });
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /** @return BelongsTo<MaintenanceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class, 'maintenance_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
