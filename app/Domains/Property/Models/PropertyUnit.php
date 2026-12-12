<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Property\Enums\UnitFurnishedStatus;
use App\Domains\Property\Enums\UnitOperationalStatus;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * PropertyUnit — the rentable unit (Phase R2, FINAL-INTEGRATED-SCHEMA
 * §2.3.2). A standalone apartment is one property with exactly one unit;
 * a building is one property with many.
 *
 * Three deliberate state axes that must never be conflated:
 *  - operational_status here = the unit's CONDITION;
 *  - listing availability lives on property_listings (R3);
 *  - occupancy is DERIVED from the active lease (R6) and is never stored —
 *    this model has no occupancy column, by design (see PropertyModelTest).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $property_id
 * @property string $unit_code
 * @property int|null $floor_number
 * @property int $bedrooms
 * @property string|null $bathrooms
 * @property string|null $area_sqm
 * @property UnitFurnishedStatus $furnished_status
 * @property UnitOperationalStatus $operational_status
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Property $property
 */
class PropertyUnit extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'workspace_id',
        'property_id',
        'unit_code',
        'floor_number',
        'bedrooms',
        'bathrooms',
        'area_sqm',
        'furnished_status',
        'operational_status',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'property_id' => 'integer',
        'floor_number' => 'integer',
        'bedrooms' => 'integer',
        'bathrooms' => 'decimal:1',
        'area_sqm' => 'decimal:2',
        'furnished_status' => UnitFurnishedStatus::class,
        'operational_status' => UnitOperationalStatus::class,
        'deleted_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['unit_code', 'floor_number', 'bedrooms', 'bathrooms', 'area_sqm', 'furnished_status', 'operational_status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('property_unit');
    }

    /**
     * The parent property (composite workspace-safe FK, RESTRICT).
     *
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * Units in working order — the precondition R3's publication gate and
     * the R4 matcher consume (a retired/unavailable unit cannot be let).
     *
     * @param  Builder<PropertyUnit>  $query
     * @return Builder<PropertyUnit>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('operational_status', UnitOperationalStatus::Active->value);
    }
}
