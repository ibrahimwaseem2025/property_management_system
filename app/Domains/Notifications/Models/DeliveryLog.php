<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Models;

use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * DeliveryLog — one append-only row of the outbound-communication
 * telemetry (Phase R8). Written exclusively by Notifications\DeliveryLogger;
 * the staff/admin read policy here is the future inspection surface's
 * entire backend contract (the R7 finance-policy doctrine).
 *
 * @property int $id
 * @property int|null $workspace_id
 * @property int|null $recipient_user_id
 * @property string $channel
 * @property string|null $notification_class
 * @property string|null $context_type
 * @property int|null $context_id
 * @property string $status
 * @property int $attempts
 * @property string|null $failure_reason
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 */
class DeliveryLog extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** Append-only telemetry: there is no "last edited" moment. */
    public const UPDATED_AT = null;

    protected $table = 'notification_delivery_logs';

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'recipient_user_id',
        'channel',
        'notification_class',
        'context_type',
        'context_id',
        'status',
        'attempts',
        'failure_reason',
        'sent_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'recipient_user_id' => 'integer',
        'channel' => 'string',
        'notification_class' => 'string',
        'context_type' => 'string',
        'context_id' => 'integer',
        'status' => 'string',
        'attempts' => 'integer',
        'failure_reason' => 'string',
        'sent_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }
}
