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
            // Phase R5: the global viewing-feedback reason vocabulary
            // (reference rows, no workspace scope).
            ViewingFeedbackCategorySeeder::class,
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
            // Phase R4: the acquisition demo dataset — a converted portal
            // inquiry, a walk-in lead, one match run with two matches and
            // one application under review (needs the listings foundation;
            // publishes the building's unit B-1 offer through the real
            // ListingLifecycle so the match run has two candidates).
            AcquisitionDemoSeeder::class,
            // Phase R5: the viewings demo dataset — one completed visit
            // with the structured feedback (interested + PRICE_HIGH +
            // owner_summary) and one upcoming appointment (needs the
            // acquisition slice's clients; rides the real ViewingLifecycle).
            ViewingDemoSeeder::class,
            // Phase R6: the lease demo dataset — the Malé application
            // advances through the REAL lease walk (approval → document v1
            // → dual signatures → active) and the offer ends `rented`
            // (needs the acquisition slice's under-review application).
            LeaseDemoSeeder::class,
            // Phase R7: the finance demo dataset — the ACTIVE lease carries
            // real money through the REAL finance walks (advance receipt,
            // deposit movements, two monthly payments incl. one partial,
            // agreement-driven fee, month-1 payout approved).
            FinanceDemoSeeder::class,
            // Phase R8: the maintenance demo dataset — the ACTIVE lease's
            // client reports a plumbing issue through the REAL ST-07 walk
            // (triage → assign → public/internal updates → resolved) with
            // one specialist-recorded, manager-approved cost.
            MaintenanceDemoSeeder::class,
            // Demo categories first, then equipment files itself under them
            // (EquipmentSeeder assigns each row an equipment_category_id).
            EquipmentCategorySeeder::class,
            // Demo file-owning module. Remove with the rest of the Equipment module.
            EquipmentSeeder::class,
        ]);
    }
}
