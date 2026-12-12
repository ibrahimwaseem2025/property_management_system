<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Files\Models\FileItem;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * PropertyMedia — gallery metadata OVER the kit's file_items (Phase R2,
 * FINAL-INTEGRATED-SCHEMA §2.3.7). The files live in file_items (the
 * property is a FileOwner); this table adds the gallery semantics —
 * caption, display order, primary image — never a copy of the file.
 * file_item_id is SET NULL so the row survives file removal; the row
 * itself cascades with its property.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $property_id
 * @property int|null $file_item_id
 * @property string|null $caption
 * @property int $display_order
 * @property bool $is_primary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Property $property
 * @property-read FileItem|null $fileItem
 */
class PropertyMedia extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** The approved table name (media is already a collective noun). */
    protected $table = 'property_media';

    protected $fillable = [
        'workspace_id',
        'property_id',
        'file_item_id',
        'caption',
        'display_order',
        'is_primary',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'property_id' => 'integer',
        'file_item_id' => 'integer',
        'display_order' => 'integer',
        'is_primary' => 'boolean',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * The gallery's property (composite workspace-safe FK, CASCADE).
     *
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * The underlying kit file (SET NULL on removal — the row stays
     * historical).
     *
     * @return BelongsTo<FileItem, $this>
     */
    public function fileItem(): BelongsTo
    {
        return $this->belongsTo(FileItem::class);
    }

    /**
     * @param  Builder<PropertyMedia>  $query
     * @return Builder<PropertyMedia>
     */
    public function scopePrimary(Builder $query): Builder
    {
        return $query->where('is_primary', true);
    }

    /**
     * @param  Builder<PropertyMedia>  $query
     * @return Builder<PropertyMedia>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('display_order')->orderBy('id');
    }
}
