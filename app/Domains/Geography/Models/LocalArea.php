<?php

declare(strict_types=1);

namespace App\Domains\Geography\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * LocalArea — a ward, district or neighbourhood inside an island (master
 * blueprint §3.4): Henveiru / Maafannu on Malé, the Hulhumalé phases on
 * Hulhumalé. Gives later phases' property addresses precision below island
 * level. Global reference data; names unique within their island.
 *
 * @property int $id
 * @property int $island_id
 * @property string $name
 * @property string|null $name_dv Dhivehi name — NULL until an authoritative source exists
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Island $island
 */
class LocalArea extends Model
{
    use HasFactory;

    protected $fillable = [
        'island_id',
        'name',
        'name_dv',
        'is_active',
    ];

    protected $casts = [
        'island_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * The island this local area belongs to.
     *
     * @return BelongsTo<Island, $this>
     */
    public function island(): BelongsTo
    {
        return $this->belongsTo(Island::class);
    }

    /**
     * Active (non-retired) local areas only.
     *
     * @param  Builder<LocalArea>  $query
     * @return Builder<LocalArea>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
