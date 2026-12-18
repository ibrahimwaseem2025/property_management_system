<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Models;

use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Enums\ViewingSentiment;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ViewingFeedback — one structured feedback record per completed viewing
 * (Phase R5, FINAL-INTEGRATED-SCHEMA §2.6.3, UNIQUE(viewing_id)).
 *
 * PRIVACY BY CONSTRUCTION (BR-45): the verbatim client words live in
 * `comments` — a STAFF-ONLY field that never serialises onto an
 * owner-facing payload. Owners see only `owner_summary` (staff-written,
 * anonymised) plus the standard reason categories via the reasons pivot.
 * The owner-insights payload shape is enforced by OwnerInsightsQuery and
 * its payload-key tests.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $viewing_id
 * @property bool|null $interested
 * @property ViewingSentiment|null $sentiment
 * @property string|null $comments staff-only
 * @property string|null $owner_summary owner-visible
 * @property int|null $submitted_by_client_profile_id
 * @property int $recorded_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Viewing $viewing
 * @property-read ClientProfile|null $submittedBy
 * @property-read User $recorder
 * @property-read Collection<int, ViewingFeedbackCategory> $categories
 */
class ViewingFeedback extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'viewing_id',
        'interested',
        'sentiment',
        'comments',
        'owner_summary',
        'submitted_by_client_profile_id',
        'recorded_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'viewing_id' => 'integer',
        'interested' => 'boolean',
        'sentiment' => ViewingSentiment::class,
        'submitted_by_client_profile_id' => 'integer',
        'recorded_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        // comments are sensitive verbatim client words — never logged.
        return LogOptions::defaults()
            ->logOnly(['interested', 'sentiment', 'owner_summary'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('viewing_feedback');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * @return BelongsTo<Viewing, $this>
     */
    public function viewing(): BelongsTo
    {
        return $this->belongsTo(Viewing::class, 'viewing_id');
    }

    /**
     * @return BelongsTo<ClientProfile, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class, 'submitted_by_client_profile_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * The standardised reasons (the §2.6.5 pivot).
     *
     * @return BelongsToMany<ViewingFeedbackCategory, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            ViewingFeedbackCategory::class,
            'viewing_feedback_reasons',
            'viewing_feedback_id',
            'feedback_category_id',
        );
    }

    /**
     * Owner-safe projection: the anonymised keys only.
     *
     * @return array<string, mixed>
     */
    public function ownerPayload(): array
    {
        return [
            'interested' => $this->interested,
            'owner_summary' => $this->owner_summary,
            'reasons' => $this->categories()->orderBy('sort_order')->pluck('code')->all(),
        ];
    }
}
