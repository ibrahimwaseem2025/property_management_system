<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * ViewingFeedbackCategory — a GLOBAL reference row of the standardised
 * feedback vocabulary (§2.6.5; no workspace_id by design, reference-table
 * convention §1). The seeder ships the approved codes; a category in use
 * cannot be deleted (RESTRICT — historical percentages never shift).
 *
 * @property int $id
 * @property string $code
 * @property string $label
 * @property int $sort_order
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ViewingFeedbackCategory extends Model
{
    /** @var array<string, string> */
    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
