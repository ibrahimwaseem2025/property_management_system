<?php

declare(strict_types=1);

use App\Domains\Geography\Models\Atoll;
use App\Domains\Geography\Models\Country;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Geography reference data (countries, atolls, islands, local areas) is the
// normalized location layer of the Phase 1 master blueprint (§3). It is
// deliberately GLOBAL reference data — no workspace_id column: every
// workspace shares one authoritative Maldives geography, and branch coverage
// (branch_service_areas) is what ties it to the branch module. Workspace
// scoping happens there, never here.

it('links an island to its atoll and its local areas', function () {
    $atoll = Atoll::factory()->create(['name' => 'Kaafu', 'code' => 'K']);
    $island = Island::factory()->create(['atoll_id' => $atoll->id, 'name' => 'Malé']);
    $ward = LocalArea::factory()->create(['island_id' => $island->id, 'name' => 'Maafannu']);

    expect($island->atoll->is($atoll))->toBeTrue()
        ->and($island->localAreas()->count())->toBe(1)
        ->and($ward->island->is($island))->toBeTrue()
        ->and($atoll->islands()->count())->toBe(1);
});

it('rejects a duplicate island name within the same atoll', function () {
    $atoll = Atoll::factory()->create();
    Island::factory()->create(['atoll_id' => $atoll->id, 'name' => 'Hulhumalé']);

    expect(fn () => Island::factory()->create(['atoll_id' => $atoll->id, 'name' => 'Hulhumalé']))
        ->toThrow(QueryException::class);
});

it('allows the same island name in different atolls', function () {
    $kaafu = Atoll::factory()->create(['name' => 'Kaafu']);
    $laamu = Atoll::factory()->create(['name' => 'Laamu']);

    Island::factory()->create(['atoll_id' => $kaafu->id, 'name' => 'Funadhoo']);
    Island::factory()->create(['atoll_id' => $laamu->id, 'name' => 'Funadhoo']);

    expect(Island::query()->where('name', 'Funadhoo')->count())->toBe(2);
});

it('rejects a duplicate local area name within the same island', function () {
    $island = Island::factory()->create();
    LocalArea::factory()->create(['island_id' => $island->id, 'name' => 'Henveiru']);

    expect(fn () => LocalArea::factory()->create(['island_id' => $island->id, 'name' => 'Henveiru']))
        ->toThrow(QueryException::class);
});

it('rejects a duplicate country ISO code', function () {
    Country::factory()->create(['iso_code' => 'MV', 'iso3_code' => 'MDV']);

    expect(fn () => Country::factory()->create(['iso_code' => 'MV', 'iso3_code' => 'XXX']))
        ->toThrow(QueryException::class);
});

it('requires an island to belong to an atoll', function () {
    // FK is NOT NULL — an island without an atoll is an invalid geography row.
    expect(fn () => DB::table('islands')->insert(['name' => 'Orphan Island', 'is_active' => true]))
        ->toThrow(QueryException::class);
});

it('scopes islands and local areas to active records', function () {
    $atoll = Atoll::factory()->create();
    $active = Island::factory()->create(['atoll_id' => $atoll->id, 'name' => 'Thilafushi']);
    Island::factory()->create(['atoll_id' => $atoll->id, 'name' => 'Retired Island', 'is_active' => false]);

    $ward = LocalArea::factory()->create(['island_id' => $active->id, 'name' => 'Industrial Zone']);
    LocalArea::factory()->create(['island_id' => $active->id, 'name' => 'Old Zone', 'is_active' => false]);

    expect(Island::query()->active()->count())->toBe(1)
        ->and(LocalArea::query()->active()->count())->toBe(1);
});
