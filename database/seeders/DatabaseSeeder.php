<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * NOTE: we intentionally do NOT use the `WithoutModelEvents` trait here.
     * stancl/tenancy's Workspace model relies on Eloquent `creating`/`created` events
     * (mapped via `$dispatchesEvents`) to fire `TenantCreated`, which in turn runs
     * the schema-creation + migration job pipeline. Silencing model events would
     * leave freshly-seeded workspaces without a Postgres schema.
     */
    public function run(): void
    {
        $this->call([
            RoleAndPermissionSeeder::class,
            WorkspaceSeeder::class,
            UserSeeder::class,
            EmailTemplateSeeder::class,
            // Module registry — must run before the modules' own seeders so the
            // enabled-flag and stats can resolve.
            ModuleSeeder::class,
            // Phase 01 geography reference data (countries, atolls, islands,
            // local areas) — global data, must exist before branch coverage
            // can map branches onto islands.
            GeographySeeder::class,
            // Phase 1 organisational foundation: the three Housing_4_Raajje
            // branches (needs the workspace + module registry rows).
            BranchSeeder::class,
            // Phase 01 branch location coverage: each branch covers the
            // island it sits on (needs the geography + branch rows).
            BranchServiceAreaSeeder::class,
            // Phase R1: the global property-type vocabulary, then the demo
            // people — staff assignments, hardened owner/client profiles
            // with encrypted identities (via IdentityVault) and structured
            // client preferences (needs workspace, roles, geography,
            // branches + property types).
            PropertyTypeSeeder::class,
            ProfileDemoSeeder::class,
            // Phase R2: the property foundation demo dataset —
            // registrations (draft/submitted/approved), the single-unit
            // Malé apartment, the 3-unit Hulhumalé building, a 60/40
            // co-ownership and a percentage management agreement (needs
            // workspaces, branches, coverage, geography, profiles).
            PropertyDemoSeeder::class,
            // Phase R3: the listings demo dataset — one published +
            // available offer on the Malé apartment and one reserved offer
            // on the Hulhumalé building's unit A-1 (publication walks go
            // through the real ListingLifecycle; needs PropertyDemoSeeder).
            ListingDemoSeeder::class,
            // Demo categories first, then equipment files itself under them
            // (EquipmentSeeder assigns each row an equipment_category_id).
            EquipmentCategorySeeder::class,
            // Demo file-owning module. Remove with the rest of the Equipment module.
            EquipmentSeeder::class,
        ]);
    }
}
