<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * PropertyRegistrationHistory — the append-only status walk of a
 * registration (FINAL-INTEGRATED-SCHEMA §2.3.4). Written exclusively by
 * PropertyLifecycle; rows cascade with their registration.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $registration_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int|null $changed_by_user_id
 * @property string|null $remarks
 * @property Carbon|null $created_at
 * @property-read PropertyRegistration $registration
 * @property-read User|null $changer
 */
class PropertyRegistrationHistory extends Model
{
    use BelongsToWorkspace;

    /** The approved table name (singular "history", not the guessed plural). */
    protected $table = 'property_registration_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'registration_id',
        'old_status',
        'new_status',
        'changed_by_user_id',
        'remarks',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'registration_id' => 'integer',
        'changed_by_user_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<PropertyRegistration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(PropertyRegistration::class, 'registration_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
