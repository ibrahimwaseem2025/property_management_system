<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Modules\Models\Module;
use Illuminate\Database\Seeder;

/**
 * Registers the built-in domain modules. Idempotent (updateOrCreate on `key`),
 * so re-seeding never duplicates or clobbers an admin's enabled/disabled choice
 * for an existing module — only the display name / morph alias are kept in sync.
 *
 * Add a row here when you add a module (mirrors the module's config default).
 */
class ModuleSeeder extends Seeder
{
    public function run(): void
    {
        $modules = [
            [
                'key' => 'equipment',
                'name' => 'Equipment',
                'morph_alias' => 'equipment',
                'enabled' => (bool) config('equipment.enabled', true),
                // The reference file-owning module: ships both files and a Log.
                'capabilities' => ['files' => true, 'log' => true],
            ],
            [
                'key' => 'equipment_category',
                'name' => 'Equipment categories',
                'morph_alias' => 'equipment_category',
                'enabled' => (bool) config('equipment_category.enabled', true),
                // The reference lean module: a Log, but no file area.
                'capabilities' => ['files' => false, 'log' => true],
                // Grouped under Equipment: shown nested on the workspace settings
                // page and disabled along with its parent (cascade).
                'parent_key' => 'equipment',
            ],
            [
                // Phase 1 organisational foundation: the workspace's physical
                // branches (Malé / Hulhumalé / Villingili) with staff + manager.
                'key' => 'branch',
                'name' => 'Branches',
                'morph_alias' => 'branch',
                'enabled' => (bool) config('branch.enabled', true),
                // Organisational metadata: a Log, but no file area.
                'capabilities' => ['files' => false, 'log' => true],
            ],
            [
                // Phase 2: the Property Owner identity records (ID document +
                // payout details stay behind the sensitive-data permission).
                'key' => 'owner_profile',
                'name' => 'Owners',
                'morph_alias' => 'owner_profile',
                'enabled' => (bool) config('owner_profile.enabled', true),
                'capabilities' => ['files' => false, 'log' => true],
            ],
            [
                // Phase 2: the Client / Tenant rental records (demographics,
                // budget, preferences).
                'key' => 'client_profile',
                'name' => 'Clients',
                'morph_alias' => 'client_profile',
                'enabled' => (bool) config('client_profile.enabled', true),
                'capabilities' => ['files' => false, 'log' => true],
            ],
            [
                // Phase R2 property foundation: registrations → approved
                // properties → units/ownerships/agreements/media. The
                // property record owns its document tree (deeds, papers)
                // through the FileOwner contract — files capability ON.
                'key' => 'properties',
                'name' => 'Properties',
                'morph_alias' => 'property',
                'enabled' => (bool) config('properties.enabled', true),
                'capabilities' => ['files' => true, 'log' => true],
            ],
            [
                // Phase R3 listings and availability: the client-visible
                // offer of a unit (publication lifecycle + search). Media
                // stays with the property's gallery (files capability OFF —
                // listing images ride property_media/file_items).
                'key' => 'listings',
                'name' => 'Listings',
                'morph_alias' => 'property_listing',
                'enabled' => (bool) config('listings.enabled', true),
                'capabilities' => ['files' => false, 'log' => true],
            ],
            [
                // Phase R4 client acquisition: the inquiry queue, the
                // matchmaker's recommendations and the application
                // pipeline. Files ride rental_application/file_items later
                // (application documents) — the module row stays lean for
                // now (files OFF, log ON).
                'key' => 'acquisition',
                'name' => 'Acquisition',
                'morph_alias' => 'client_inquiry',
                'enabled' => (bool) config('acquisition.enabled', true),
                'capabilities' => ['files' => false, 'log' => true],
            ],
            [
                // Phase R6 leases: the contract pipeline owns its document
                // tree (generated PDFs + drawn signatures) through the
                // FileOwner contract — files capability ON, alias `lease`.
                'key' => 'leases',
                'name' => 'Leases',
                'morph_alias' => 'lease',
                'enabled' => (bool) config('leases.enabled', true),
                'capabilities' => ['files' => true, 'log' => true],
            ],
            [
                // Phase R7 finance: the cash ledger, deposit liability,
                // agreement-driven fees and the monthly owner payouts. The
                // payout owns its AR-13 statement PDF through the FileOwner
                // contract — files ON, alias `owner_payout`.
                'key' => 'finance',
                'name' => 'Finance',
                'morph_alias' => 'owner_payout',
                'enabled' => (bool) config('finance.enabled', true),
                'capabilities' => ['files' => true, 'log' => true],
            ],
            [
                // Phase R8 maintenance: the ST-07 repair pipeline. The
                // request owns its photo/document tree (UC-17 report
                // photos) through the FileOwner contract — files ON,
                // alias `maintenance_request`.
                'key' => 'maintenance',
                'name' => 'Maintenance',
                'morph_alias' => 'maintenance_request',
                'enabled' => (bool) config('maintenance.enabled', true),
                'capabilities' => ['files' => true, 'log' => true],
            ],
        ];

        foreach ($modules as $module) {
            $row = Module::query()->firstOrNew(['key' => $module['key']]);
            $row->name = $module['name'];
            $row->morph_alias = $module['morph_alias'];
            // Grouping is a code-defined relationship, so keep it in sync on
            // every re-seed (like morph_alias / capabilities).
            $row->parent_key = $module['parent_key'] ?? null;
            // Keep declared capabilities in sync with the code on every re-seed.
            $row->capabilities = $module['capabilities'];
            // Only seed `enabled` + `features` on first create (respecting the
            // config flag); on re-seed the admin's on/off + feature choices are
            // preserved. New modules default every shipped capability to "on".
            if (! $row->exists) {
                $row->enabled = $module['enabled'];
                $row->features = $module['capabilities'];
            }
            $row->save();
        }
    }
}
