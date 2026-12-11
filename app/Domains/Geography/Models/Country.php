<?php

declare(strict_types=1);

namespace App\Domains\Geography\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Country — ISO 3166-1 reference row (master blueprint §3.1). Global data
 * shared by every workspace; later phases use it for identity issuing
 * countries and client nationality. Managed through seeders, not CRUD.
 *
 * @property int $id
 * @property string $iso_code ISO 3166-1 alpha-2 (unique business key)
 * @property string|null $iso3_code ISO 3166-1 alpha-3 (optional)
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Country extends Model
{
    use HasFactory;

    protected $fillable = [
        'iso_code',
        'iso3_code',
        'name',
    ];

    /**
     * Pinned to the central connection — reference data lives in the one
     * shared database, like Branch.
     */
    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }
}
