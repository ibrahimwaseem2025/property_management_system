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
 * ClientProfile — a Client / Tenant's rental record (Phase 2), one per user:
 * contact info, demographics, budget and preferences. Not workspace-scoped
 * (belongs 1:1 to the user); isolation is enforced at the controller.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $phone
 * @property string|null $alt_phone
 * @property Carbon|null $date_of_birth
 * @property string|null $nationality
 * @property int|null $household_size
 * @property string|null $preferred_islands
 * @property int|null $min_bedrooms
 * @property int|null $max_bedrooms
 * @property string $furnished
 * @property string|null $max_rent_budget
 * @property string $currency
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
class ClientProfile extends Model
{
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'user_id',
        'phone',
        'alt_phone',
        'date_of_birth',
        'nationality',
        'household_size',
        'preferred_islands',
        'min_bedrooms',
        'max_bedrooms',
        'furnished',
        'max_rent_budget',
        'currency',
        'notes',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'date_of_birth' => 'date',
        'household_size' => 'integer',
        'min_bedrooms' => 'integer',
        'max_bedrooms' => 'integer',
        'max_rent_budget' => 'decimal:2',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['phone', 'alt_phone', 'nationality', 'household_size', 'preferred_islands', 'min_bedrooms', 'max_bedrooms', 'furnished', 'max_rent_budget', 'currency'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('client_profile');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
