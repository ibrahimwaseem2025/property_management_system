<?php

namespace Database\Seeders;

use App\Domains\Access\Models\Permission;
use App\Domains\Access\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seeds the workspace-scoped role templates.
 *
 * `Admin`, `Editor`, and `User` are role **templates**: the role rows
 * themselves carry `team_id = null` (they're definitions, not assignments),
 * and each per-workspace assignment in `model_has_roles` stamps the workspace
 * id as `team_id`. Every `hasRole`/`can` check then auto-scopes to whichever
 * workspace is active.
 *
 * Platform-wide super-user access is NOT a role — it's a boolean flag on the
 * user row (`users.is_super_admin`). Spatie's team schema forces
 * `model_has_roles.team_id` to be non-null, so "global" role assignments
 * aren't representable there; seeding + checking SuperAdmin via a column
 * keeps that distinction clean.
 */
class RoleAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $workspacePermissions = [
            'view dashboard',
            'manage workspace users',     // invite / remove members of the active workspace
            'manage workspace settings',  // toggle workspace-level feature flags
            'manage profile',
            // File manager — gate each mutation individually so workspace-Admins
            // can carve out read-only roles by removing a subset of these.
            'upload files',
            'create folders',
            'rename files',
            'delete files',
            'share files',
            // Company-shared Files. `manage company files` is the catch-all
            // for admin-level actions (delete anyone's shared file, unshare a
            // link, edit any folder regardless of creator) — it doesn't grant
            // the basic `view`/`upload`/... permissions on its own.
            'view company files',
            'upload to company files',
            'create company folders',
            'share files to company',
            'manage company files',
            // Cross-cutting override: holders can manage any FileItem regardless
            // of owner. Granted to workspace Admins so they can curate building
            // / workspace / etc. file trees that aren't strictly "company" or
            // "personal". SuperAdmin always passes the policy without this.
            'manage all files',
            // Module-content management: create / edit / delete Equipment (its
            // items, their categories, and their documents). Granted to Editors
            // too, so a content editor can manage the module without holding the
            // admin-level "manage company files". New file-owning modules can add
            // their own "manage <module>" permission the same way.
            'manage equipment',
            // Branch module (Phase 1 organisational foundation): create / edit /
            // archive branches and assign their staff + managers. Admins and
            // Editors — viewing branches needs no permission, every member of
            // the workspace can see the org structure.
            'manage branches',
            // Owner/Client profiles (Phase 2). Viewing needs an explicit
            // permission — a person's contact details are PII, unlike the
            // org-structure branch list. Sensitive owner data (ID document +
            // payout details) is gated separately so a manager role can be
            // trusted with profiles but not with bank numbers.
            'view owner profiles',
            'manage owner profiles',
            'view owner sensitive data',
            'view client profiles',
            'manage client profiles',
            // Properties module (Phase R2). Verification is its own
            // permission so a "verifier" role can be carved out without
            // full edit rights (Specialist provisioning: Staff hold all
            // three per the property-specialist dashboard spec).
            'view properties',
            'manage properties',
            'verify properties',
            // Listings module (Phase R3). Publication approval is its own
            // permission: Staff prepare and edit offers, but the decision
            // to put an offer live (approved_by stamped) is manager-level.
            // Owner/Client portal access is identity-based self-service —
            // no listings permission involved.
            'view listings',
            'manage listings',
            'publish listings',
            // Acquisition module (Phase R4): the inquiry queue is the front
            // desk's; matches + applications are the specialist's review
            // lane. Owner/Client portal access is identity-based self-
            // service — no acquisition permission involved.
            'view inquiries',
            'manage inquiries',
            'manage matches',
            'manage applications',
            // Viewings + feedback (Phase R5) extend the acquisition module:
            // the front desk SCHEDULES, the specialist completes and records
            // the structured feedback (the BAC matrix lives in the policy).
            'manage viewings',
            'record viewing feedback',
            // Leases (Phase R6): approval is manager-level (BR-52 four-eyes
            // — the permission is the structural half of the gate).
            'view leases',
            'manage leases',
            'approve leases',
            // Finance (Phase R7): BR-76 — recording is Specialist/Branch-
            // Manager grade, Receptionist has NO financial access; the
            // approval gate (`approve payouts`) is manager-level (BR-74).
            'view finance',
            'record payments',
            'manage allocations',
            'manage deposits',
            'manage fees',
            'approve payouts',
            // Maintenance (Phase R8): the ST-07 repair lane. Recording a
            // cost and approving it ride the same operational permission —
            // the four-eyes rule (no self-approval) lives in the
            // MaintenanceLifecycle service. Portal submission is
            // identity-based (BR-80): Owner/Client hold NO maintenance
            // permission; the Receptionist reads (the matrix's R).
            'view maintenance',
            'manage maintenance',
            'record maintenance costs',
        ];

        foreach ($workspacePermissions as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        // Workspace-scoped role templates. The role rows are team-agnostic;
        // the assignment in model_has_roles carries the team id.
        $adminRole = Role::firstOrCreate(['name' => 'Admin']);
        $adminRole->syncPermissions($workspacePermissions);

        $editorRole = Role::firstOrCreate(['name' => 'Editor']);
        $editorRole->syncPermissions([
            'view dashboard',
            'manage profile',
            'upload files',
            'create folders',
            'rename files',
            'delete files',
            'share files',
            'view company files',
            'upload to company files',
            'create company folders',
            'share files to company',
            // Editors manage the Equipment module's content (but not company-file
            // administration).
            'manage equipment',
            // Editors run the Branch module too (create/edit branches, assign
            // staff and managers) — same "content editor" carve-out as Equipment.
            'manage branches',
        ]);

        $userRole = Role::firstOrCreate(['name' => 'User']);
        $userRole->syncPermissions([
            'view dashboard',
            'manage profile',
            'upload files',
            'create folders',
            'rename files',
            'delete files',
            'share files',
            // Users can see the company area and contribute their own files,
            // but can't upload-into or manage the native company tree —
            // Editors+ handle folder organisation.
            'view company files',
            'share files to company',
        ]);

        // ── Housing_4_Raajje organisational roles (Phase 2) ────────────────
        // Branch Manager: runs a branch — full profile administration on
        // owners and clients, including the sensitive ID/payout payload.
        // Platform administration (users, settings) stays out of reach.
        $branchManagerRole = Role::firstOrCreate(['name' => 'Branch Manager']);
        $branchManagerRole->syncPermissions([
            'view dashboard',
            'manage profile',
            'upload files',
            'create folders',
            'rename files',
            'delete files',
            'share files',
            'view company files',
            'manage branches',
            'view owner profiles',
            'manage owner profiles',
            'view owner sensitive data',
            'view client profiles',
            'manage client profiles',
            'view properties',
            'manage properties',
            'verify properties',
            // Branch Manager runs the full listing pipeline: prepares,
            // edits, and approves publication (approved_by stamped).
            'view listings',
            'manage listings',
            'publish listings',
            // R4/R5: the full acquisition lane + viewings and feedback.
            'view inquiries',
            'manage inquiries',
            'manage matches',
            'manage applications',
            'manage viewings',
            'record viewing feedback',
            // R6: lease approval is the Branch Manager's (BR-52).
            'view leases',
            'manage leases',
            'approve leases',
            // R7: the Branch Manager runs the branch's money end to end —
            // including the BR-74 deposit-refund and payout approval gates.
            'view finance',
            'record payments',
            'manage allocations',
            'manage deposits',
            'manage fees',
            'approve payouts',
            // R8: the Branch Manager runs the repair lane end to end,
            // including the four-eyes cost approvals.
            'view maintenance',
            'manage maintenance',
            'record maintenance costs',
        ]);

        // Staff / Property Specialist: works with tenants and owners day to
        // day — manages clients, sees owner contact info, but never the
        // sensitive owner payload (ID document, payout details).
        $staffRole = Role::firstOrCreate(['name' => 'Staff']);
        $staffRole->syncPermissions([
            'view dashboard',
            'manage profile',
            'upload files',
            'create folders',
            'rename files',
            'delete files',
            'share files',
            'view company files',
            'view owner profiles',
            'view client profiles',
            'manage client profiles',
            // Property Specialist provisioning decision (roadmap R2): the
            // specialist dashboard owns verification queues and property
            // edits — view + manage + verify. R3 listings: the specialist
            // prepares and edits offers, but publication approval stays
            // manager-level (no `publish listings`).
            'view properties',
            'manage properties',
            'verify properties',
            'view listings',
            'manage listings',
            // R4: the specialist owns matches + applications (and the
            // inquiry queue beyond the front desk's hand-off).
            'view inquiries',
            'manage inquiries',
            'manage matches',
            'manage applications',
            // R5: viewings + feedback recording (completion requires it).
            'manage viewings',
            'record viewing feedback',
            // R6: the specialist prepares leases; APPROVAL stays
            // manager-level (no `approve leases` — the four-eyes gate).
            'view leases',
            'manage leases',
            // R7 (BR-76): the Specialist records payments and works the
            // allocation/deposit/fee lanes; payout APPROVAL stays
            // manager-level (no `approve payouts`).
            'view finance',
            'record payments',
            'manage allocations',
            'manage deposits',
            'manage fees',
            // R8: the Specialist works the ST-07 lane (triage, assign,
            // updates, costs) — the cost four-eyes stays service-level.
            'view maintenance',
            'manage maintenance',
            'record maintenance costs',
        ]);

        // Receptionist: front desk — client intake and lookups. No owner
        // administration, no sensitive data.
        $receptionistRole = Role::firstOrCreate(['name' => 'Receptionist']);
        $receptionistRole->syncPermissions([
            'view dashboard',
            'manage profile',
            'view owner profiles',
            'view client profiles',
            'manage client profiles',
            // Front desk sees the property inventory and the live listings
            // for lookups and walk-in inquiries — view-only (no manage/
            // verify/publish).
            'view properties',
            'view listings',
            // R4: the front desk runs the inquiry queue (walk-ins are its
            // bread and butter) — but not the match/application review lane.
            'view inquiries',
            'manage inquiries',
            // R5: the receptionist SCHEDULES viewings; completion and
            // feedback stay with the specialist (no `record viewing
            // feedback` — the BAC matrix in ViewingPolicy).
            'manage viewings',
            // R6: the front desk sees the lease calendar for hand-offs —
            // view-only (no manage/approve).
            'view leases',
            // R8: the matrix's R on maintenance — the desk can READ the
            // repair lane (lookups, hand-offs) but not manage it.
            'view maintenance',
        ]);

        // External audiences — self-service only. They see their own
        // dashboard and manage their own account + profile; every
        // workspace-management permission stays out of reach.
        $ownerRole = Role::firstOrCreate(['name' => 'Owner']);
        $ownerRole->syncPermissions([
            'view dashboard',
            'manage profile',
        ]);

        $clientRole = Role::firstOrCreate(['name' => 'Client']);
        $clientRole->syncPermissions([
            'view dashboard',
            'manage profile',
        ]);
    }
}
