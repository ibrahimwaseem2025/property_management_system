<?php

declare(strict_types=1);

use App\Domains\Settings\Models\AppSetting;
use Illuminate\Support\Facades\Cache;

it('returns a usable, existing model when read from cache', function () {
    $first = AppSetting::current();
    expect($first)->toBeInstanceOf(AppSetting::class)
        ->and($first->exists)->toBeTrue();

    // Second call is served from cache and rehydrated — must still be a real,
    // existing model (not an incomplete/detached one).
    $second = AppSetting::current();
    expect($second)->toBeInstanceOf(AppSetting::class)
        ->and($second->id)->toBe($first->id)
        ->and($second->exists)->toBeTrue();
});

/**
 * Plant a pre-business-settings cache entry: the plain attribute array the
 * old `rememberForever` payload held, minus every key added after the
 * original create-table migration.
 */
function seedLegacyAppSettingCache(): void
{
    $attributes = AppSetting::query()->firstOrFail()->getAttributes();

    unset($attributes['max_open_applications_per_client'], $attributes['min_lease_term_months'], $attributes['max_lease_term_months'], $attributes['viewing_feedback_min_responses'], $attributes['renewal_reminder_days_first'], $attributes['renewal_reminder_days_second']);

    Cache::forever(AppSetting::CACHE_KEY, $attributes);
}

it('recovers business-rule defaults from a legacy cache entry missing newer settings', function () {
    AppSetting::current(); // ensure the singleton row exists with DB defaults
    seedLegacyAppSettingCache();

    $recovered = AppSetting::current();

    expect($recovered->min_lease_term_months)->toBe(1)
        ->and($recovered->max_lease_term_months)->toBe(120)
        ->and($recovered->max_open_applications_per_client)->toBe(5)
        ->and($recovered->viewing_feedback_min_responses)->toBe(3)
        ->and($recovered->renewal_reminder_days_first)->toBe(60)
        ->and($recovered->renewal_reminder_days_second)->toBe(30);

    // The repaired entry serves complete values again on the next read.
    expect(AppSetting::current()->max_lease_term_months)->toBe(120);
});

it('recovers customized DB values, not defaults, from a legacy cache entry', function () {
    AppSetting::current()->forceFill([
        'min_lease_term_months' => 6,
        'max_lease_term_months' => 36,
        'max_open_applications_per_client' => 2,
        'viewing_feedback_min_responses' => 4,
        'renewal_reminder_days_first' => 45,
        'renewal_reminder_days_second' => 15,
    ])->save();

    seedLegacyAppSettingCache();

    $recovered = AppSetting::current();

    expect($recovered->min_lease_term_months)->toBe(6)
        ->and($recovered->max_lease_term_months)->toBe(36)
        ->and($recovered->max_open_applications_per_client)->toBe(2)
        ->and($recovered->viewing_feedback_min_responses)->toBe(4)
        ->and($recovered->renewal_reminder_days_first)->toBe(45)
        ->and($recovered->renewal_reminder_days_second)->toBe(15);
});

it('preserves legitimate null values instead of repairing them to defaults', function () {
    AppSetting::current()->update([
        'default_personal_storage_bytes' => null,
        'maintenance_message' => null,
        'default_entity_storage_bytes' => null,
    ]);

    // Two reads: the second is served from the repaired/healthy cache entry.
    AppSetting::current();
    $settings = AppSetting::current();

    expect($settings->default_personal_storage_bytes)->toBeNull()
        ->and($settings->maintenance_message)->toBeNull()
        ->and($settings->default_entity_storage_bytes)->toBeNull()
        ->and($settings->max_lease_term_months)->toBe(120);
});

it('recreates a missing settings record with canonical defaults', function () {
    AppSetting::current();

    AppSetting::query()->firstOrFail()->delete();
    Cache::forget(AppSetting::CACHE_KEY);

    $recreated = AppSetting::current();

    expect($recreated->exists)->toBeTrue()
        ->and($recreated->min_lease_term_months)->toBe(1)
        ->and($recreated->max_lease_term_months)->toBe(120)
        ->and($recreated->max_open_applications_per_client)->toBe(5)
        ->and(AppSetting::query()->count())->toBe(1);
});

it('busts the cache when the settings record is deleted', function () {
    AppSetting::current(); // warm the cache
    expect(Cache::get(AppSetting::CACHE_KEY))->not->toBeNull();

    AppSetting::query()->firstOrFail()->delete();

    expect(Cache::get(AppSetting::CACHE_KEY))->toBeNull();
});

it('serves healthy cache hits without querying the settings table', function () {
    AppSetting::current(); // warm the cache

    $connection = (new AppSetting)->getConnection();
    $connection->enableQueryLog();
    $connection->flushQueryLog();

    AppSetting::current();
    AppSetting::current();

    $settingsQueries = collect($connection->getQueryLog())
        ->filter(fn (array $entry): bool => str_contains($entry['query'], 'app_settings'));

    expect($settingsQueries)->toHaveCount(0);
});

it('persists updates through the cached model without creating a duplicate row', function () {
    AppSetting::current(); // warm the cache

    AppSetting::current()->update(['registration_open' => false]);

    // The cache was busted on save, so the next read reflects the change…
    expect(AppSetting::current()->registration_open)->toBeFalse();
    // …and we updated the singleton row rather than inserting a second one
    // (which would happen if the rehydrated model wasn't marked as existing).
    expect(AppSetting::query()->count())->toBe(1);
});
