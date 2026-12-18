<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Models;

use App\Domains\Acquisition\Enums\InquirySource;
use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Exceptions\InvalidInquiryTransition;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Concerns\BelongsToWorkspace;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ClientInquiry — one queue row for portal inquiries and receptionist
 * walk-ins (Phase R4, FINAL-INTEGRATED-SCHEMA §2.5.1). Identifiable by a
 * linked client profile OR by contact name + (phone or email); the link is
 * set once, by InquiryLifecycle::identify, and never re-pointed.
 *
 * Write-path lockdown: `status` and `client_profile_id` are NOT
 * mass-assignable — the lifecycle owns the walk and the identification.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $branch_id
 * @property int|null $listing_id
 * @property int|null $property_id
 * @property int|null $client_profile_id
 * @property int|null $assigned_to_user_id
 * @property string $inquiry_reference
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_email
 * @property InquirySource $source
 * @property string|null $subject
 * @property string|null $message
 * @property InquiryStatus $status
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Branch $branch
 * @property-read PropertyListing|null $listing
 * @property-read Property|null $property
 * @property-read ClientProfile|null $clientProfile
 * @property-read User|null $assignedTo
 * @property-read User|null $creator
 * @property-read Collection<int, InquiryStatusHistory> $statusHistory
 */
class ClientInquiry extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'workspace_id',
        'branch_id',
        'listing_id',
        'property_id',
        'inquiry_reference',
        'contact_name',
        'contact_phone',
        'contact_email',
        'source',
        'subject',
        'message',
        'assigned_to_user_id',
        'created_by_user_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'workspace_id' => 'integer',
        'branch_id' => 'integer',
        'listing_id' => 'integer',
        'property_id' => 'integer',
        'client_profile_id' => 'integer',
        'assigned_to_user_id' => 'integer',
        'source' => InquirySource::class,
        'status' => InquiryStatus::class,
        'created_by_user_id' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    public function getActivitylogOptions(): LogOptions
    {
        // The status walk is NOT logged here — inquiry_status_history is its
        // authoritative append-only record.
        return LogOptions::defaults()
            ->logOnly(['subject', 'message', 'contact_name', 'contact_phone', 'contact_email', 'assigned_to_user_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('client_inquiry');
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The referenced offer, for portal inquiries (composite RESTRICT).
     *
     * @return BelongsTo<PropertyListing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class);
    }

    /**
     * Snapshot of the offer's property, set with the listing (composite RESTRICT).
     *
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * The identified client (set once — composite RESTRICT).
     *
     * @return BelongsTo<ClientProfile, $this>
     */
    public function clientProfile(): BelongsTo
    {
        return $this->belongsTo(ClientProfile::class);
    }

    /**
     * The staff member handling the inquiry (current assignment, SET NULL).
     *
     * @return BelongsTo<User, $this>
     */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<InquiryStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(InquiryStatusHistory::class, 'inquiry_id');
    }

    // ── Transition helpers ──────────────────────────────────────────────────

    /**
     * Whether moving to $target is legal under the approved inquiry map.
     */
    public function canTransitionTo(InquiryStatus $target): bool
    {
        return in_array($target->value, InquiryStatus::transitions()[$this->status->value] ?? [], true);
    }

    /**
     * Guard every status write: illegal transitions fail loudly BEFORE any
     * mutation happens (the service maps this to a friendly 422).
     *
     * @throws InvalidInquiryTransition
     */
    public function assertTransitionTo(InquiryStatus $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw new InvalidInquiryTransition(
                "An inquiry in status '{$this->status->value}' cannot move to '{$target->value}'.",
            );
        }
    }

    // ── Queue scopes ────────────────────────────────────────────────────────

    /**
     * The live queue: everything not yet converted or closed.
     *
     * @param  Builder<ClientInquiry>  $query
     * @return Builder<ClientInquiry>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', [InquiryStatus::Converted->value, InquiryStatus::Closed->value]);
    }

    /**
     * @param  Builder<ClientInquiry>  $query
     * @return Builder<ClientInquiry>
     */
    public function scopeStatus(Builder $query, InquiryStatus|string $status): Builder
    {
        return $query->where('status', $status instanceof InquiryStatus ? $status->value : $status);
    }
}
