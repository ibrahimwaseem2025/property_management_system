<?php

namespace App\Domains\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class AppSetting extends Model
{
    /**
     * Cache key for the singleton settings row. `current()` is read on every
     * request (Inertia share + EnforceAppSettings), so we cache it in Redis and
     * bust the cache whenever the row is written.
     */
    public const CACHE_KEY = 'app_settings:current';

    /**
     * Cached-payload format version. The payload is
     * `['version' => self::CACHE_VERSION, 'attributes' => [...]]`; anything
     * else under CACHE_KEY (including the pre-versioning plain attribute
     * array) is treated as stale and reloaded from the DB. Bump this whenever
     * the key set of {@see self::defaults()} changes.
     */
    public const CACHE_VERSION = 2;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        $forget = static fn () => Cache::forget(self::CACHE_KEY);
        static::saved($forget);
        static::deleted($forget);
    }

    public function getConnectionName(): ?string
    {
        return config('workspaces.database.central_connection');
    }

    protected $casts = [
        'site_up' => 'boolean',
        'registration_open' => 'boolean',
        'login_enabled' => 'boolean',
        'require_email_verification' => 'boolean',
        'require_2fa_for_admins' => 'boolean',
        'send_welcome_notification' => 'boolean',
        'files_feature_enabled' => 'boolean',
        'max_share_days' => 'integer',
        'default_personal_storage_bytes' => 'integer',
        'default_entity_storage_bytes' => 'integer',
        'max_upload_bytes' => 'integer',
        'chat_max_upload_bytes' => 'integer',
        // Phase R4/R5/R6 business rules (BR-32 cap, BR-53 term bounds,
        // UD-17 anonymity threshold, BR-85 reminder windows).
        'max_open_applications_per_client' => 'integer',
        'min_lease_term_months' => 'integer',
        'max_lease_term_months' => 'integer',
        'viewing_feedback_min_responses' => 'integer',
        'renewal_reminder_days_first' => 'integer',
        'renewal_reminder_days_second' => 'integer',
    ];

    /**
     * The single authoritative source for fresh-install setting defaults.
     * Used only when the singleton row is first created — an existing row's
     * values always win. Every key here must exist as a column (see the
     * `*_app_settings_table` migrations); adding a setting means adding the
     * column, an entry below, and bumping {@see self::CACHE_VERSION} in the
     * same change so stale cache entries are detected and reloaded.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'site_up' => true,
            'registration_open' => true,
            'login_enabled' => true,
            'require_email_verification' => true,
            'default_role' => 'User',
            'require_2fa_for_admins' => false,
            'send_welcome_notification' => true,
            'maintenance_message' => null,
            'announcement_banner' => null,
            'announcement_severity' => 'info',
            // Files on by default so a fresh install has a usable file
            // system right away — admins can still flip it off globally
            // from /admin/settings if they don't want it.
            'files_feature_enabled' => true,
            'max_share_days' => 7,
            // 5 GB baseline per user, cascading down through the 3-tier
            // resolution. Workspace/user overrides still take precedence —
            // this is the "nothing configured" fallback.
            'default_personal_storage_bytes' => 5 * 1024 * 1024 * 1024,
            'default_entity_storage_bytes' => null,
            // 50 MB per-file upload ceiling out of the box.
            'max_upload_bytes' => 50 * 1024 * 1024,
            // 10 MB per chat attachment out of the box.
            'chat_max_upload_bytes' => 10 * 1024 * 1024,
            // Phase R4-R6 business rules.
            'max_open_applications_per_client' => 5,   // BR-32 / UD-07
            'min_lease_term_months' => 1,              // BR-53
            'max_lease_term_months' => 120,            // BR-53
            'viewing_feedback_min_responses' => 3,     // BR-46 / UD-17
            'renewal_reminder_days_first' => 60,       // BR-85
            'renewal_reminder_days_second' => 30,      // BR-85
        ];
    }

    public static function current(): self
    {
        // Cache the attribute ARRAY, not the model — phpredis can't round-trip a
        // serialized Eloquent model (it comes back as __PHP_Incomplete_Class,
        // the same reason Pulse uses the database cache). An array of scalars is
        // safe. Rehydrate into a model marked as existing so callers can still
        // ->update() it.
        //
        // The entry is validated before use: a payload from before a setting
        // column existed (or before any future {@see self::defaults()} change)
        // would silently resolve the missing setting to null/0 — e.g. lease
        // term bounds of 0–0 rejecting every application. Stale entries are
        // forgotten and reloaded from the DB row, whose values (migration
        // defaults for untouched columns, admin choices otherwise) are
        // authoritative. Healthy hits cost no extra queries: the check is
        // in-memory `array_key_exists`, so legitimate nulls (nullable
        // settings) are never mistaken for missing keys.
        $payload = Cache::get(self::CACHE_KEY);

        if (! self::isUsableCachePayload($payload)) {
            $payload = [
                'version' => self::CACHE_VERSION,
                'attributes' => static::query()->firstOrCreate([], self::defaults())->getAttributes(),
            ];
            Cache::forever(self::CACHE_KEY, $payload);
        }

        /** @var array{version: int, attributes: array<string, mixed>} $payload */
        return (new self)->newFromBuilder($payload['attributes']);
    }

    /**
     * Whether a cached payload is versioned and carries every key in
     * {@see self::defaults()}. Key *presence* is checked (not non-nullness) —
     * several settings are legitimately null.
     */
    private static function isUsableCachePayload(mixed $payload): bool
    {
        if (! is_array($payload) || ($payload['version'] ?? null) !== self::CACHE_VERSION) {
            return false;
        }

        $attributes = $payload['attributes'] ?? null;

        if (! is_array($attributes)) {
            return false;
        }

        foreach (array_keys(self::defaults()) as $key) {
            if (! array_key_exists($key, $attributes)) {
                return false;
            }
        }

        return true;
    }
}
