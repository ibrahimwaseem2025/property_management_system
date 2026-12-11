<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Profiles\Models\ClientProfile;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * PropertyType — global reference vocabulary (master blueprint §5.1):
 * apartment, flat, house, commercial_unit. Registrations (R2) classify
 * properties against it; client preferences (R1) pivot onto it. Managed
 * through PropertyTypeSeeder, not CRUD — like the geography tables.
 *
 * @property int $id
 * @property string $code stable business key (unique)
 * @property string $name display name
 * @property string|null $description
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PropertyType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Pinned to the central connection — global reference data, like
     * Branch and the geography tables.
     */
    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * Client profiles preferring this type (reverse pivot lookup used by
     * the matching engine).
     *
     * @return BelongsToMany<ClientProfile, $this>
     */
    public function clientProfiles(): BelongsToMany
    {
        return $this->belongsToMany(
            ClientProfile::class,
            'client_preferred_property_types',
            'property_type_id',
            'client_profile_id',
        );
    }
}
