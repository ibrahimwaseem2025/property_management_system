<?php

use App\Domains\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

it('allowlist Pulse dashboard payload classes for cache unserialization', function () {
    expect(config('cache.serializable_classes'))->toBe([
        Collection::class,
        stdClass::class,
        User::class,
        CarbonImmutable::class,
    ]);
});

it('round-trips a Pulse dashboard payload through a serializing cache store', function () {
    // DatabaseStore shares the same serialize/unserialize + allowed_classes
    // code path as RedisStore/FileStore, so it proves the config-driven
    // round-trip without needing a live Redis in the test env.
    $store = new DatabaseStore(
        DB::connection(),
        'cache',
        '',
        'cache_locks',
        [2, 100],
        86_400,
        config('cache.serializable_classes')
    );

    $user = User::factory()->make();

    // Mirrors RemembersQueries::remember() + the Usage card: an array wrapping
    // a Collection of (object) casts embedding a resolved User model, plus the
    // CarbonImmutable timestamps the Servers/Exceptions cards embed.
    $updatedAt = CarbonImmutable::createFromTimestamp(1_700_000_000);
    $payload = [collect([(object) ['key' => 1, 'user' => $user, 'count' => 3, 'updated_at' => $updatedAt]]), 1.5, '2026-01-01 00:00:00'];

    $store->put('pulse-dashboard-probe', $payload, 60);
    $back = $store->get('pulse-dashboard-probe');

    expect($back[0])->toBeInstanceOf(Collection::class)
        ->and($back[0][0])->toBeInstanceOf(stdClass::class)
        ->and($back[0][0]->user)->toBeInstanceOf(User::class)
        ->and($back[0][0]->user->email)->toBe($user->email)
        ->and($back[0][0]->count)->toBe(3)
        ->and($back[0][0]->updated_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($back[0][0]->updated_at->toDateTimeString())->toBe($updatedAt->toDateTimeString())
        ->and($back[1])->toBe(1.5)
        ->and($back[2])->toBe('2026-01-01 00:00:00');
});
