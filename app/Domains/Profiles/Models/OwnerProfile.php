<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Models;

use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * OwnerProfile — a Property Owner's identity record (Phase 2), one per user.
 *
 * NOT a workspace-scoped table: the profile belongs to the (global) user.
 * Workspace isolation is enforced at the controller — the profile's user
 * must be a member of the active workspace, otherwise 404.
 *
 * Sensitive columns (ID document + payout details) must never be logged and
 * only leave the backend inside the controller's dedicated `sensitive`
 * payload for permitted viewers. Everything else is safe to expose.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $phone
 * @property string|null $alt_phone
 * @property string|null $address
 * @property string|null $island
 * @property string $id_type
 * @property string|null $id_number
 * @property Carbon|null $id_expiry_date
 * @property string $payout_method
 * @property string|null $bank_name
 * @property string|null $bank_account_number
 * @property string|null $bank_account_holder
 * @property string|null $payout_notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
class OwnerProfile extends Model
{
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'user_id',
        'phone',
        'alt_phone',
        'address',
        'island',
        'id_type',
        'id_number',
        'id_expiry_date',
        'payout_method',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'payout_notes',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'id_expiry_date' => 'date',
    ];

    /** Sensitive attribute names — excluded from activity logs. */
    public const SENSITIVE = [
        'id_type',
        'id_number',
        'id_expiry_date',
        'payout_method',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'payout_notes',
    ];

    /**
     * Pinned to the central connection — the profile lives beside its user.
     */
    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * Audit trail for contact fields only. Logging an ID or bank number into
     * the activity log would create a second copy of regulated data — the
     * sensitive columns are deliberately absent.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['phone', 'alt_phone', 'address', 'island'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('owner_profile');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
