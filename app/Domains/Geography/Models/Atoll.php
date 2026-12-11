<?php

declare(strict_types=1);

namespace App\Domains\Geography\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Atoll — one of the administrative atoll divisions of the Maldives (master
 * blueprint §3.2). Top of the location hierarchy atolls → islands →
 * local_areas. Global reference data; managed through seeders.
 *
 * @property int $id
 * @property string $name
 * @property string|null $name_dv Dhivehi name — NULL until an authoritative source exists
 * @property string|null $code canonical administrative abbreviation (HA, HD, K, …)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Island> $islands
 */
class Atoll extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'name_dv',
        'code',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * Islands inside this atoll.
     *
     * @return HasMany<Island, $this>
     */
    public function islands(): HasMany
    {
        return $this->hasMany(Island::class);
    }
}
