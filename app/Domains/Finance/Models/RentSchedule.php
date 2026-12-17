<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use App\Domains\Finance\Enums\RentScheduleStatus;
use App\Domains\Finance\Enums\ScheduleChargeKind;
use App\Domains\Finance\Enums\ScheduleSource;
use App\Domains\Leases\Models\Lease;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * RentSchedule — one receivable row of the lease (BR-70): the advance and
 * one monthly rent per term month, written exclusively by
 * Finance\ScheduleGenerator (activation seam + rolling scheduler). The
 * settlement state is DERIVED from allocations (BR-73) — AllocationService
 * is the only writer of `status`/`settled_at`; `void` is a correction
 * path (ScheduleGenerator::voidSchedule) whose period may be recreated.
 * "Overdue" is computed (due date passed, not settled), never stored.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $lease_id
 * @property Carbon $period_month
 * @property Carbon $due_date
 * @property string $amount
 * @property RentScheduleStatus $status
 * @property ScheduleChargeKind $charge_kind
 * @property ScheduleSource $generated_from
 * @property Carbon|null $settled_at
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lease $lease
 * @property-read Collection<int, PaymentAllocation> $allocations
 */
class RentSchedule extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'lease_id',
        'period_month',
        'due_date',
        'amount',
        'charge_kind',
        'status',
        'generated_from',
        'settled_at',
        'voided_at',
        'void_reason',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'lease_id' => 'integer',
        'period_month' => 'date',
        'due_date' => 'date',
        'amount' => 'decimal:2',
        'charge_kind' => ScheduleChargeKind::class,
        'status' => RentScheduleStatus::class,
        'generated_from' => ScheduleSource::class,
        'settled_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class, 'lease_id');
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'rent_schedule_id');
    }

    /**
     * Live (non-void) rows — what allocation may target.
     *
     * @param  Builder<RentSchedule>  $query
     * @return Builder<RentSchedule>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [RentScheduleStatus::Pending->value, RentScheduleStatus::Partial->value]);
    }

    /**
     * Oldest-due-first ordering — the auto-allocation walk.
     *
     * @param  Builder<RentSchedule>  $query
     * @return Builder<RentSchedule>
     */
    public function scopeByDueDate(Builder $query): Builder
    {
        return $query->orderBy('due_date')->orderBy('id');
    }
}
