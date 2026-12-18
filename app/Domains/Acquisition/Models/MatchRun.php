<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Models;

use App\Domains\Acquisition\Enums\MatchRunStatus;
use App\Domains\Acquisition\Enums\MatchRunTrigger;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * MatchRun — the traceability header of every matching execution (Phase
 * R4, FINAL-INTEGRATED-SCHEMA §2.5.3). The criteria snapshot is the
 * referenced preference row (SET NULL keeps the reference when the row is
 * ever deleted); the counts record what the engine actually scanned and
 * wrote; the status carries the running → completed|failed outcome.
 *
 * Rows are RESTRICT-protected while matches reference them — a run can
 * never vanish under a recommendation's feet.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $client_profile_id
 * @property int|null $client_preference_id
 * @property MatchRunTrigger $trigger
 * @property MatchRunStatus $status
 * @property int $candidates_evaluated
 * @property int $matches_created
 * @property Carbon $generated_at
 * @property int|null $generated_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ClientProfile $clientProfile
 * @property-read ClientPreference|null $clientPreference
 * @property-read User|null $generatedBy
 * @property-read Collection<int, PropertyMatch> $matches
 */
class MatchRun extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'client_profile_id',
        'client_preference_id',
        'trigger',
        'status',
        'candidates_evaluated',
        'matches_created',
        'generated_at',
        'generated_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'client_profile_id' => 'integer',
        'client_preference_id' => 'integer',
        'trigger' => MatchRunTrigger::class,
        'status' => MatchRunStatus::class,
        'candidates_evaluated' => 'integer',
        'matches_created' => 'integer',
        'generated_at' => 'datetime',
        'generated_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'candidates_evaluated', 'matches_created', 'trigger'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('match_run');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * @return BelongsTo<ClientProfile, $this>
     */
    public function clientProfile(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class);
    }

    /**
     * The criteria reference for this run (SET NULL — the snapshot
     * reference the approved schema designates).
     *
     * @return BelongsTo<ClientPreference, $this>
     */
    public function clientPreference(): BelongsTo
    {
        return $this->belongsTo(ClientPreference::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by_user_id');
    }

    /**
     * @return HasMany<PropertyMatch, $this>
     */
    public function matches(): HasMany
    {
        return $this->hasMany(PropertyMatch::class, 'match_run_id');
    }
}
