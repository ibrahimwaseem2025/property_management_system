<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Property\Models\PropertyType;
use Illuminate\Database\Seeder;

/**
 * Property types — the global reference vocabulary (master blueprint
 * §5.1) that registrations (R2) and client preferences (R1) classify
 * against. Idempotent firstOrCreate on the code; re-seeding never clobbers
 * manual edits.
 */
class PropertyTypeSeeder extends Seeder
{
    /**
     * The seeded vocabulary — the approved set from the final schema.
     *
     * @var array<int, array{code: string, name: string, description: string}>
     */
    private const TYPES = [
        ['code' => 'apartment', 'name' => 'Apartment', 'description' => 'Self-contained residential unit within a larger building.'],
        ['code' => 'flat', 'name' => 'Flat', 'description' => 'Single-storey residential unit, typically ground level.'],
        ['code' => 'house', 'name' => 'House', 'description' => 'Free-standing residential building.'],
        ['code' => 'commercial_unit', 'name' => 'Commercial Unit', 'description' => 'Shop, office or other commercially zoned space.'],
    ];

    public function run(): void
    {
        foreach (self::TYPES as $type) {
            PropertyType::firstOrCreate(
                ['code' => $type['code']],
                ['name' => $type['name'], 'description' => $type['description'], 'is_active' => true],
            );
        }
    }
}
