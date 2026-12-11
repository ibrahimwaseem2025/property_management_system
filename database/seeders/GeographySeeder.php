<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Geography\Models\Atoll;
use App\Domains\Geography\Models\Country;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use Illuminate\Database\Seeder;

/**
 * Phase 01 geography reference data (master blueprint §3): the ISO 3166
 * country starter set, the 19 administrative atolls of the Maldives, the
 * three operational islands (Malé, Hulhumalé, Villingili — matching the
 * three seeded branches) and the documented sub-areas of Malé and Hulhumalé.
 *
 * GLOBAL reference data: one authoritative geography shared by every
 * workspace. Idempotent throughout (firstOrCreate on the blueprint's natural
 * keys: country iso_code, atoll code, (atoll_id, name), (island_id, name)) so
 * re-seeding never duplicates rows and never clobbers manual edits.
 *
 * Deliberate data decisions (see docs/phases/phase_01_geography/geography.md):
 *  - `name_dv` / `island_code` stay NULL — Dhivehi spellings and official
 *    island codes are NOT invented; populate them from an authoritative
 *    source when one is available.
 *  - Countries are a curated starter set (Maldives + the South-Asian labour
 *    corridor and common visitor markets), not the full ISO catalogue —
 *    extendable reference data.
 */
class GeographySeeder extends Seeder
{
    /**
     * ISO 3166-1: [alpha-2, alpha-3, English short name].
     *
     * @var array<int, array{string, string, string}>
     */
    private const COUNTRIES = [
        // Home market and the regional labour corridor.
        ['MV', 'MDV', 'Maldives'],
        ['IN', 'IND', 'India'],
        ['LK', 'LKA', 'Sri Lanka'],
        ['BD', 'BGD', 'Bangladesh'],
        ['NP', 'NPL', 'Nepal'],
        ['PK', 'PAK', 'Pakistan'],
        ['BT', 'BTN', 'Bhutan'],
        ['MM', 'MMR', 'Myanmar'],
        ['TH', 'THA', 'Thailand'],
        ['VN', 'VNM', 'Vietnam'],
        ['KH', 'KHM', 'Cambodia'],
        ['LA', 'LAO', 'Laos'],
        ['PH', 'PHL', 'Philippines'],
        ['ID', 'IDN', 'Indonesia'],
        ['MY', 'MYS', 'Malaysia'],
        ['SG', 'SGP', 'Singapore'],
        ['BN', 'BRN', 'Brunei'],
        ['CN', 'CHN', 'China'],
        ['JP', 'JPN', 'Japan'],
        ['KR', 'KOR', 'South Korea'],
        // Common visitor and expatriate markets.
        ['RU', 'RUS', 'Russia'],
        ['UA', 'UKR', 'Ukraine'],
        ['GB', 'GBR', 'United Kingdom'],
        ['IE', 'IRL', 'Ireland'],
        ['DE', 'DEU', 'Germany'],
        ['FR', 'FRA', 'France'],
        ['IT', 'ITA', 'Italy'],
        ['ES', 'ESP', 'Spain'],
        ['PT', 'PRT', 'Portugal'],
        ['NL', 'NLD', 'Netherlands'],
        ['BE', 'BEL', 'Belgium'],
        ['CH', 'CHE', 'Switzerland'],
        ['AT', 'AUT', 'Austria'],
        ['SE', 'SWE', 'Sweden'],
        ['NO', 'NOR', 'Norway'],
        ['DK', 'DNK', 'Denmark'],
        ['FI', 'FIN', 'Finland'],
        ['IS', 'ISL', 'Iceland'],
        ['PL', 'POL', 'Poland'],
        ['CZ', 'CZE', 'Czechia'],
        ['HU', 'HUN', 'Hungary'],
        ['RO', 'ROU', 'Romania'],
        ['GR', 'GRC', 'Greece'],
        ['MT', 'MLT', 'Malta'],
        ['CY', 'CYP', 'Cyprus'],
        ['TR', 'TUR', 'Türkiye'],
        ['AE', 'ARE', 'United Arab Emirates'],
        ['SA', 'SAU', 'Saudi Arabia'],
        ['QA', 'QAT', 'Qatar'],
        ['KW', 'KWT', 'Kuwait'],
        ['BH', 'BHR', 'Bahrain'],
        ['OM', 'OMN', 'Oman'],
        ['EG', 'EGY', 'Egypt'],
        ['KE', 'KEN', 'Kenya'],
        ['ZA', 'ZAF', 'South Africa'],
        ['AU', 'AUS', 'Australia'],
        ['NZ', 'NZL', 'New Zealand'],
        ['US', 'USA', 'United States'],
        ['CA', 'CAN', 'Canada'],
        ['BR', 'BRA', 'Brazil'],
    ];

    /**
     * The 19 administrative atoll divisions, [code, English name].
     *
     * @var array<int, array{string, string}>
     */
    private const ATOLLS = [
        ['HA', 'Haa Alifu'],
        ['HD', 'Haa Dhaalu'],
        ['SH', 'Shaviyani'],
        ['N', 'Noonu'],
        ['R', 'Raa'],
        ['B', 'Baa'],
        ['LH', 'Lhaviyani'],
        ['K', 'Kaafu'],
        ['AA', 'Alifu Alifu'],
        ['AD', 'Alifu Dhaalu'],
        ['V', 'Vaavu'],
        ['M', 'Meemu'],
        ['F', 'Faafu'],
        ['DH', 'Dhaalu'],
        ['L', 'Laamu'],
        ['GA', 'Gaafu Alifu'],
        ['GD', 'Gaafu Dhaalu'],
        ['GN', 'Gnaviyani'],
        ['S', 'Seenu'],
    ];

    /**
     * The operational islands, keyed by atoll code. These are the three
     * Housing_4_Raajje branch locations — extendable reference data, not the
     * full Maldives island catalogue.
     *
     * @var array<string, array<int, string>>
     */
    private const ISLANDS = [
        'K' => ['Malé', 'Hulhumalé', 'Villingili'],
    ];

    /**
     * Documented sub-areas, keyed by island name. Malé's four historic
     * wards; Hulhumalé's two development phases. Villingili has no
     * documented sub-areas yet.
     *
     * @var array<string, array<int, string>>
     */
    private const LOCAL_AREAS = [
        'Malé' => ['Henveiru', 'Galolhu', 'Maafannu', 'Macchangolhi'],
        'Hulhumalé' => ['Hulhumalé Phase 1', 'Hulhumalé Phase 2'],
    ];

    public function run(): void
    {
        foreach (self::COUNTRIES as [$iso2, $iso3, $name]) {
            Country::firstOrCreate(
                ['iso_code' => $iso2],
                ['iso3_code' => $iso3, 'name' => $name],
            );
        }

        foreach (self::ATOLLS as [$code, $name]) {
            Atoll::firstOrCreate(
                ['code' => $code],
                ['name' => $name],
            );
        }

        foreach (self::ISLANDS as $atollCode => $names) {
            $atoll = Atoll::query()->where('code', $atollCode)->first();

            if ($atoll === null) {
                $this->command->warn("Atoll '{$atollCode}' not found; skipping its islands. Run the atoll seed first.");

                continue;
            }

            foreach ($names as $name) {
                Island::firstOrCreate(
                    ['atoll_id' => $atoll->id, 'name' => $name],
                    ['is_active' => true],
                );
            }
        }

        foreach (self::LOCAL_AREAS as $islandName => $names) {
            $island = Island::query()->where('name', $islandName)->first();

            if ($island === null) {
                $this->command->warn("Island '{$islandName}' not found; skipping its local areas.");

                continue;
            }

            foreach ($names as $name) {
                LocalArea::firstOrCreate(
                    ['island_id' => $island->id, 'name' => $name],
                    ['is_active' => true],
                );
            }
        }
    }
}
