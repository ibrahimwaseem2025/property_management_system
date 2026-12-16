<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Models;

use App\Domains\Acquisition\Enums\MatchSource;
use App\Domains\Acquisition\Enums\PropertyMatchStatus;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * PropertyMatch — one traceable recommendation (Phase R4, FINAL-INTEGRATED-
 * SCHEMA §2.5.4). A match is NEVER a reservation or a lease: it points a
 * client at an offer with a score and structured, demographic-free reasons.
 *
 * One LIVE recommendation per (listing, client) — the global pair unique —
 * and the matchmaker REFRESHES it on rerun (score/reason, never the status
 * of an already-contacted/dismissed row). `converted` is written only by
 * the lease service (R6); the column is not mass-assignable.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $match_run_id
 * @property int $client_profile_id
 * @property int|null $client_preference_id
 * @property int $listing_id
 * @property int $property_unit_id
 * @property string|null $match_score
 * @property array<string, mixed>|null $match_reason
 * @property MatchSource $match_source
 * @property PropertyMatchStatus $status
 * @property Carbon $generated_at
 * @property int|null $reviewed_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MatchRun|null $run
 * @property-read ClientProfile $clientProfile
 * @property-read ClientPreference|null $clientPreference
 * @property-read PropertyListing $listing
 * @property-read PropertyUnit $unit
 * @property-read User|null $reviewer
 */
class PropertyMatch extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'match_run_id',
        'client_profile_id',
        'client_preference_id',
        'listing_id',
        'property_unit_id',
        'match_score',
        'match_reason',
        'match_source',
        'generated_at',
        'reviewed_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'match_run_id' => 'integer',
        'client_profile_id' => 'integer',
        'client_preference_id' => 'integer',
        'listing_id' => 'integer',
        'property_unit_id' => 'integer',
        'match_score' => 'decimal:2',
        'match_reason' => 'array',
        'match_source' => MatchSource::class,
        'status' => PropertyMatchStatus::class,
        'generated_at' => 'datetime',
        'reviewed_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['match_score', 'match_source', 'status', 'reviewed_by_user_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('property_match');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * The engine run that produced this row (NULL for staff hand-matches).
     *
     * @return BelongsTo<MatchRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(MatchRun::class, 'match_run_id');
    }

    /**
     * @return BelongsTo<ClientProfile, $this>
     */
    public function clientProfile(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class);
    }

    /**
     * @return BelongsTo<ClientPreference, $this>
     */
    public function clientPreference(): BelongsTo
    {
        return $this->belongsTo(ClientPreference::class);
    }

    /**
     * @return BelongsTo<PropertyListing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class);
    }

    /**
     * The unit snapshot — survives listing withdrawal (composite RESTRICT).
     *
     * @return BelongsTo<PropertyUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(PropertyUnit::class, 'property_unit_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    // ── Queue scopes ────────────────────────────────────────────────────────

    /**
     * The specialist's work list: live recommendations not yet dismissed.
     *
     * @param  Builder<PropertyMatch>  $query
     * @return Builder<PropertyMatch>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNotIn('status', [
            PropertyMatchStatus::Dismissed->value,
            PropertyMatchStatus::Converted->value,
        ]);
    }

    /**
     * @param  Builder<PropertyMatch>  $query
     * @return Builder<PropertyMatch>
     */
    public function scopeForClient(Builder $query, ClientProfile|int $client): Builder
    {
        return $query->where('client_profile_id', $client instanceof ClientProfile ? $client->id : $client);
    }
}
