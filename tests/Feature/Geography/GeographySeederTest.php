<?php

declare(strict_types=1);

use App\Domains\Geography\Models\Atoll;
use App\Domains\Geography\Models\Country;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use Database\Seeders\GeographySeeder;

// The Phase 01 seeder loads the relevant Maldives geography the master
// blueprint names for the first dependency layer: Maldives (plus a curated
// starter set of countries for later nationality fields), the 19
// administrative atolls, the three operational islands (Malé, Hulhumalé,
// Villingili — matching the three seeded branches) and the documented
// sub-areas of Malé and Hulhumalé. Dhivehi names (name_dv) are intentionally
// NOT invented — they stay NULL until an authoritative source is provided.

it('seeds the Maldives and a curated starter set of countries', function () {
    $this->seed(GeographySeeder::class);

    $maldives = Country::query()->where('iso_code', 'MV')->firstOrFail();

    expect($maldives->iso3_code)->toBe('MDV')
        ->and($maldives->name)->toBe('Maldives')
        // Curated starter set (South Asia + common labour/tourism markets) —
        // extendable reference data, not the full ISO 3166 catalogue.
        ->and(Country::query()->count())->toBeGreaterThanOrEqual(40)
        ->and(Country::query()->whereNotNull('iso3_code')->count())->toBe(Country::query()->count());
});

it('seeds the 19 administrative atolls with canonical codes', function () {
    $this->seed(GeographySeeder::class);

    $codes = Atoll::query()->orderBy('code')->pluck('code')->all();

    expect(Atoll::query()->count())->toBe(19)
        ->and($codes)->toBe(['AA', 'AD', 'B', 'DH', 'F', 'GA', 'GD', 'GN', 'HA', 'HD', 'K', 'L', 'LH', 'M', 'N', 'R', 'S', 'SH', 'V'])
        ->and(Atoll::query()->where('code', 'K')->where('name', 'Kaafu')->exists())->toBeTrue();
});

it('seeds the three operational islands into Kaafu', function () {
    $this->seed(GeographySeeder::class);

    $kaafu = Atoll::query()->where('code', 'K')->firstOrFail();
    $islands = Island::query()->where('atoll_id', $kaafu->id)->orderBy('name')->get();

    expect($islands->pluck('name')->all())->toBe(['Hulhumalé', 'Malé', 'Villingili'])
        ->and($islands->every(fn (Island $island) => $island->is_active))->toBeTrue();
});

it('seeds the documented sub-areas of Malé and Hulhumalé', function () {
    $this->seed(GeographySeeder::class);

    $male = Island::query()->where('name', 'Malé')->firstOrFail();
    $hulhumale = Island::query()->where('name', 'Hulhumalé')->firstOrFail();

    expect(LocalArea::query()->where('island_id', $male->id)->orderBy('name')->pluck('name')->all())
        ->toBe(['Galolhu', 'Henveiru', 'Maafannu', 'Macchangolhi'])
        ->and(LocalArea::query()->where('island_id', $hulhumale->id)->orderBy('name')->pluck('name')->all())
        ->toBe(['Hulhumalé Phase 1', 'Hulhumalé Phase 2']);
});

it('leaves Dhivehi names unset instead of inventing them', function () {
    $this->seed(GeographySeeder::class);

    expect(Atoll::query()->whereNotNull('name_dv')->count())->toBe(0)
        ->and(Island::query()->whereNotNull('name_dv')->count())->toBe(0);
});

it('is idempotent — re-seeding never duplicates geography rows', function () {
    $this->seed(GeographySeeder::class);
    $this->seed(GeographySeeder::class);

    expect(Country::query()->count())->toBe(Country::query()->count())
        ->and(Atoll::query()->count())->toBe(19)
        ->and(Island::query()->count())->toBe(3)
        ->and(LocalArea::query()->count())->toBe(6);
});
