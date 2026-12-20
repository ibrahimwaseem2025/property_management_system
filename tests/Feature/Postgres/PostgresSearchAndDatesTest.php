<?php

declare(strict_types=1);

use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * H1.3 — PostgreSQL search and date-boundary smoke tests. These run on the
 * `pgsql` connection only (they prove ENGINE behaviour: ILIKE semantics,
 * the pg_trgm GIN index serving leading-wildcard fuzzy search, and native
 * DATE/TIMESTAMP boundary handling). The equivalent SQLite surfaces are
 * covered by the suites listed in
 * docs/updates/2026-12-19-postgresql-17-verification.md.
 */
beforeEach(function () {
    if (! CatalogInspection::isPgsql()) {
        $this->markTestSkipped('PostgreSQL search/date smoke tests (H1.3) run on the pgsql connection only.');
    }

    $this->seed(DatabaseSeeder::class);
});

it('performs case-insensitive ILIKE search and keeps LIKE case-sensitive (the engine difference the driver guards exist for)', function () {
    // Seeded emails are lowercase — the uppercase pattern must match only
    // through ILIKE, and never through LIKE (PG LIKE is case-sensitive,
    // unlike SQLite's LIKE; this is exactly why every search surface is
    // driver-guarded).
    expect(DB::table('users')->where('email', 'ilike', '%ADMIN%')->count())->toBeGreaterThan(0)
        ->and(DB::table('users')->where('email', 'like', '%ADMIN%')->count())->toBe(0)
        ->and(DB::table('users')->where('email', 'ilike', '%admin%')->count())->toBeGreaterThan(0);
});

it('serves fuzzy search through the pg_trgm GIN index and matches mid-word fragments', function () {
    // Distinctive fragment that only a trigram index can serve with a
    // leading wildcard on PG.
    User::factory()->createOne([
        'first_name' => 'Maadhoofuzzy',
        'last_name' => 'Probe',
        'email' => 'maadhoo-fuzzy-probe@example.test',
    ]);

    expect(DB::table('users')->where('first_name', 'ilike', '%adhoofu%')->count())->toBe(1);

    // The GIN trigram index is not just present — the planner reaches for
    // it when a full scan is not an option.
    DB::statement('SET enable_seqscan = off');
    try {
        expect(CatalogInspection::explainPlan("SELECT * FROM users WHERE first_name ILIKE '%adhoofu%'"))
            ->toContain('users_first_name_trgm_idx')
            ->and(CatalogInspection::explainPlan("SELECT * FROM users WHERE email ILIKE '%fuzzy-probe%'"))
            ->toContain('users_email_trgm_idx');
    } finally {
        DB::statement('SET enable_seqscan = on');
    }
});

it('hides a lapsed listing from the searchable surface and keeps a live one visible (R3-D3 on native timestamps)', function () {
    $listingId = DB::table('property_listings')
        ->where('publication_status', 'published')
        ->where('availability_status', 'available')
        ->value('id');

    expect($listingId)->not->toBeNull();

    $searchable = fn (): bool => DB::table('property_listings')->where('id', $listingId)
        ->where('publication_status', 'published')
        ->where('availability_status', 'available')
        ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
        ->exists();

    // Live window → searchable.
    expect($searchable())->toBeTrue();

    // Lapsed expires_at (one minute ago) → the dead offer disappears from
    // search even before the scheduled expire() transition runs.
    DB::table('property_listings')->where('id', $listingId)
        ->update(['expires_at' => now()->subMinute()]);

    expect($searchable())->toBeFalse();

    // The window re-opens on a future timestamp — the PG timestamp
    // comparison is exact (no string-date drift).
    DB::table('property_listings')->where('id', $listingId)
        ->update(['expires_at' => now()->addMinute()]);

    expect($searchable())->toBeTrue();
});

it('handles native DATE boundaries on rent schedules (whereDate exactness)', function () {
    $lease = DB::table('leases')->firstOrFail();

    $todayId = DB::table('rent_schedules')->insertGetId([
        'workspace_id' => $lease->workspace_id,
        'lease_id' => $lease->id,
        'period_month' => '2030-01-01',
        'charge_kind' => 'rent',
        'due_date' => now()->toDateString(),
        'amount' => '1000.00',
        'status' => 'pending',
        'generated_from' => 'activation',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $yesterdayId = DB::table('rent_schedules')->insertGetId([
        'workspace_id' => $lease->workspace_id,
        'lease_id' => $lease->id,
        'period_month' => '2030-02-01',
        'charge_kind' => 'rent',
        'due_date' => now()->subDay()->toDateString(),
        'amount' => '1000.00',
        'status' => 'pending',
        'generated_from' => 'activation',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $ids = DB::table('rent_schedules')->whereDate('due_date', now()->toDateString())->pluck('id');

    expect($ids)->toContain($todayId)
        ->not->toContain($yesterdayId);
});

it('matches exact availability dates on the native DATE column (property_listings.available_from)', function () {
    $listingId = DB::table('property_listings')->value('id');

    DB::table('property_listings')->where('id', $listingId)->update(['available_from' => '2026-01-15']);

    expect(DB::table('property_listings')->where('id', $listingId)
        ->whereDate('available_from', '2026-01-15')->exists())->toBeTrue()
        ->and(DB::table('property_listings')->where('id', $listingId)
            ->whereDate('available_from', '2026-01-14')->exists())->toBeFalse();
});
