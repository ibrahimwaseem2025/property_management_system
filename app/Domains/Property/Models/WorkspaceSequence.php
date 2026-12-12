<?php

declare(strict_types=1);

namespace App\Domains\Property\Models;

use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * WorkspaceSequence — one monotonic counter per (workspace, sequence_type)
 * (FINAL-INTEGRATED-SCHEMA §2.1.1). Rows are created lazily by the
 * ReferenceAllocator with a unique-violation retry; the counter itself is
 * only ever moved by the allocator's single atomic UPDATE (+1) and is never
 * decremented — a consumer transaction that rolls back takes its increment
 * with it (gaps are acceptable, phantom burns are not).
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $sequence_type
 * @property string|null $prefix
 * @property int $current_value
 * @property string|null $reset_period
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 */
class WorkspaceSequence extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'workspace_id',
        'sequence_type',
        'prefix',
        'current_value',
        'reset_period',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'current_value' => 'integer',
    ];

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
