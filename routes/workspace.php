<?php

declare(strict_types=1);

use App\Domains\Acquisition\Http\Controllers\ApplicationController;
use App\Domains\Acquisition\Http\Controllers\ClientApplicationController;
use App\Domains\Acquisition\Http\Controllers\InquiryController;
use App\Domains\Acquisition\Http\Controllers\MatchController;
use App\Domains\Branches\Http\Controllers\BranchController;
use App\Domains\Branches\Http\Controllers\BranchServiceAreaController;
use App\Domains\Equipment\Http\Controllers\EquipmentController;
use App\Domains\EquipmentCategory\Http\Controllers\EquipmentCategoryController;
use App\Domains\Files\Http\Controllers\CompanyFileController;
use App\Domains\Files\Http\Controllers\CompanyFileTrashController;
use App\Domains\Files\Http\Controllers\EntityFileController;
use App\Domains\Files\Http\Controllers\FileItemController;
use App\Domains\Files\Http\Controllers\FileShareController;
use App\Domains\Files\Http\Controllers\FileTrashController;
use App\Domains\Finance\Http\Controllers\ClientFinanceController;
use App\Domains\Finance\Http\Controllers\ManagementFeeController;
use App\Domains\Finance\Http\Controllers\OwnerFinanceController;
use App\Domains\Finance\Http\Controllers\OwnerPayoutController;
use App\Domains\Finance\Http\Controllers\PaymentAllocationController;
use App\Domains\Finance\Http\Controllers\PaymentController;
use App\Domains\Finance\Http\Controllers\RentScheduleController;
use App\Domains\Finance\Http\Controllers\SecurityDepositController;
use App\Domains\Leases\Http\Controllers\LeaseController;
use App\Domains\Leases\Http\Controllers\LeaseDocumentController;
use App\Domains\Leases\Http\Controllers\LeaseSignatureController;
use App\Domains\Listings\Http\Controllers\ClientListingController;
use App\Domains\Listings\Http\Controllers\ListingController;
use App\Domains\Maintenance\Http\Controllers\ClientMaintenanceController;
use App\Domains\Maintenance\Http\Controllers\MaintenanceCostController;
use App\Domains\Maintenance\Http\Controllers\MaintenanceRequestController;
use App\Domains\Notifications\Http\Controllers\NotificationController;
use App\Domains\Profiles\Http\Controllers\ClientProfileController;
use App\Domains\Profiles\Http\Controllers\OwnerProfileController;
use App\Domains\Property\Http\Controllers\PropertyController;
use App\Domains\Property\Http\Controllers\PropertyMediaController;
use App\Domains\Property\Http\Controllers\PropertyRegistrationController;
use App\Domains\Property\Http\Controllers\PropertyUnitController;
use App\Domains\Users\Http\Controllers\AvatarController;
use App\Domains\Viewings\Http\Controllers\OwnerInsightsController;
use App\Domains\Viewings\Http\Controllers\ViewingController;
use App\Domains\Workspaces\Http\Controllers\DashboardController;
use App\Domains\Workspaces\Http\Controllers\WorkspaceInvitationController;
use App\Domains\Workspaces\Http\Controllers\WorkspaceMembersController;
use App\Domains\Workspaces\Http\Controllers\WorkspaceModuleController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Workspace-scoped routes (shared between single- and multi-tenant modes)
|--------------------------------------------------------------------------
|
| This file lists the routes that a logged-in user owns inside a workspace.
| It's mounted from `bootstrap/app.php` in one of two shapes depending on
| `config('workspaces.enabled')`:
|
|   - enabled  → prefix `/w/{workspace}`, middleware auth+verified+ResolveWorkspace,
|                name prefix `workspace.`
|   - disabled → root paths, middleware auth+verified, no name prefix
|
| Keep this file as a flat list of route definitions only — no `prefix()`,
| `middleware()`, or `name()` wrappers here. The mounting side decides that.
*/

Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

Route::get('/profile', fn () => Inertia::render('Profile'))->name('profile');
Route::post('/profile/avatar', [AvatarController::class, 'store'])->name('profile.avatar.store');
Route::delete('/profile/avatar', [AvatarController::class, 'destroy'])->name('profile.avatar.destroy');

Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.readAll');
Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
Route::delete('/notifications', [NotificationController::class, 'destroyAll'])->name('notifications.destroyAll');

// Personal file system (tenant + per-user opt-in enforced in controller)
Route::get('/files', [FileItemController::class, 'index'])->name('files.index');
Route::get('/files/trash', [FileTrashController::class, 'index'])->name('files.trash.index');
Route::post('/files/trash/{id}/restore', [FileTrashController::class, 'restore'])
    ->whereNumber('id')
    ->name('files.trash.restore');
Route::delete('/files/trash/{id}', [FileTrashController::class, 'forceDelete'])
    ->whereNumber('id')
    ->name('files.trash.forceDelete');
Route::delete('/files/trash', [FileTrashController::class, 'empty'])->name('files.trash.empty');

// Company-shared files. Literal segments registered before `/files/{folder}`
// so "company" isn't swallowed by the numeric folder binding.
Route::get('/files/company', [CompanyFileController::class, 'index'])->name('files.company.index');
Route::get('/files/company/trash', [CompanyFileTrashController::class, 'index'])->name('files.company.trash.index');
Route::post('/files/company/trash/{id}/restore', [CompanyFileTrashController::class, 'restore'])
    ->whereNumber('id')
    ->name('files.company.trash.restore');
Route::delete('/files/company/trash/{id}', [CompanyFileTrashController::class, 'forceDelete'])
    ->whereNumber('id')
    ->name('files.company.trash.forceDelete');
Route::post('/files/company/folder', [CompanyFileController::class, 'storeFolder'])->name('files.company.folder.store');
Route::post('/files/company', [CompanyFileController::class, 'store'])
    ->middleware('company.storage.available')
    ->name('files.company.store');
Route::get('/files/company/{folder}', [CompanyFileController::class, 'index'])
    ->whereNumber('folder')
    ->name('files.company.show');
Route::patch('/files/company/{file}', [CompanyFileController::class, 'update'])
    ->whereNumber('file')
    ->name('files.company.update');
Route::delete('/files/company/{file}', [CompanyFileController::class, 'destroy'])
    ->whereNumber('file')
    ->name('files.company.destroy');
Route::get('/files/company/{file}/download', [CompanyFileController::class, 'download'])
    ->whereNumber('file')
    ->name('files.company.download');
Route::delete('/files/company/links/{link}', [CompanyFileController::class, 'unlink'])
    ->whereNumber('link')
    ->name('files.company.links.destroy');

// Share/unshare a personal file to the workspace's company tree.
Route::post('/files/{file}/share-to-company', [FileItemController::class, 'share'])
    ->whereNumber('file')
    ->name('files.shareToCompany');
Route::delete('/files/{file}/share-to-company', [FileItemController::class, 'unshare'])
    ->whereNumber('file')
    ->name('files.unshareFromCompany');

// Bulk actions — literal /files/bulk/* segments, registered before the
// numeric {folder} catch-all below.
Route::get('/files/folders', [FileItemController::class, 'folders'])->name('files.folders');
Route::post('/files/bulk/delete', [FileItemController::class, 'bulkDelete'])->name('files.bulk.delete');
Route::post('/files/bulk/move', [FileItemController::class, 'bulkMove'])->name('files.bulk.move');
Route::get('/files/bulk/zip', [FileItemController::class, 'bulkZip'])->name('files.bulk.zip');

Route::get('/files/{folder}', [FileItemController::class, 'index'])
    ->whereNumber('folder')
    ->name('files.show');
Route::post('/files/folder', [FileItemController::class, 'storeFolder'])->name('files.folder.store');
Route::post('/files', [FileItemController::class, 'store'])
    ->middleware('storage.available')
    ->name('files.store');
Route::patch('/files/{file}', [FileItemController::class, 'update'])
    ->whereNumber('file')
    ->name('files.update');
Route::delete('/files/{file}', [FileItemController::class, 'destroy'])
    ->whereNumber('file')
    ->name('files.destroy');
Route::get('/files/{file}/download', [FileItemController::class, 'download'])
    ->whereNumber('file')
    ->name('files.download');
Route::get('/files/{file}/details', [FileItemController::class, 'details'])
    ->whereNumber('file')
    ->name('files.details');
Route::get('/files/{file}/text', [FileItemController::class, 'text'])
    ->whereNumber('file')
    ->name('files.text');

// Share-link management (creating / listing / revoking links). Public viewing
// of shared items is in routes/web.php under /share/*.
Route::get('/files/{file}/shares', [FileShareController::class, 'index'])
    ->whereNumber('file')
    ->name('files.shares.index');
Route::post('/files/{file}/shares', [FileShareController::class, 'store'])
    ->whereNumber('file')
    ->name('files.shares.store');
Route::post('/files/{file}/shares/signed', [FileShareController::class, 'quickSignedLink'])
    ->whereNumber('file')
    ->name('files.shares.signed');
Route::delete('/files/shares/{share}', [FileShareController::class, 'destroy'])->name('files.shares.destroy');

// Generic entity-file mutations — the reusable "attach files to any entity"
// kit. The owner is passed as owner_type/owner_id and authorized via
// FileItemPolicy + the owner's canManageFiles rules, so this works for any
// FileOwner entity (Asset today, Vehicle/Medicine/Building tomorrow).
Route::post('/entity-files/folder', [EntityFileController::class, 'storeFolder'])->name('entity-files.folder.store');
Route::post('/entity-files', [EntityFileController::class, 'store'])
    ->middleware('storage.available')
    ->name('entity-files.store');
Route::patch('/entity-files/{file}', [EntityFileController::class, 'update'])->whereNumber('file')->name('entity-files.update');
Route::delete('/entity-files/{file}', [EntityFileController::class, 'destroy'])->whereNumber('file')->name('entity-files.destroy');
Route::get('/entity-files/{file}/download', [EntityFileController::class, 'download'])->whereNumber('file')->name('entity-files.download');

// Equipment module — the reference file-owning entity + its document area.
// Gated per-request by the `module:equipment` middleware (reads the `modules`
// registry), so toggling it in /admin/modules takes effect immediately and
// survives `route:cache`. Remove the app/Domains/Equipment module + this block
// to drop it.
//
// Literal segments (export, bulk/*, trash) are registered BEFORE the numeric
// {equipment} catch-all so e.g. /equipment/export isn't swallowed as an id.
Route::middleware('module:equipment')->group(function (): void {
    Route::get('/equipment', [EquipmentController::class, 'index'])->name('equipment.index');
    Route::post('/equipment', [EquipmentController::class, 'store'])->name('equipment.store');
    Route::get('/equipment/export', [EquipmentController::class, 'export'])->name('equipment.export');
    Route::get('/equipment/bulk/zip', [EquipmentController::class, 'bulkZip'])->name('equipment.bulk.zip');
    Route::post('/equipment/bulk/delete', [EquipmentController::class, 'bulkDestroy'])->name('equipment.bulk.delete');
    Route::post('/equipment/bulk/update', [EquipmentController::class, 'bulkUpdate'])->name('equipment.bulk.update');
    Route::get('/equipment/trash', [EquipmentController::class, 'trash'])->name('equipment.trash');
    Route::post('/equipment/trash/{id}/restore', [EquipmentController::class, 'restore'])->whereNumber('id')->name('equipment.trash.restore');
    Route::delete('/equipment/trash/{id}', [EquipmentController::class, 'forceDelete'])->whereNumber('id')->name('equipment.trash.forceDelete');

    Route::get('/equipment/{equipment}/live-row', [EquipmentController::class, 'liveRow'])->whereNumber('equipment')->name('equipment.live-row');
    Route::get('/equipment/{equipment}', [EquipmentController::class, 'show'])->whereNumber('equipment')->name('equipment.show');
    Route::get('/equipment/{equipment}/folders/{folder}', [EquipmentController::class, 'show'])
        ->whereNumber('equipment')->whereNumber('folder')->name('equipment.folder');
    Route::put('/equipment/{equipment}', [EquipmentController::class, 'update'])->whereNumber('equipment')->name('equipment.update');
    Route::patch('/equipment/{equipment}/cover', [EquipmentController::class, 'setCover'])->whereNumber('equipment')->name('equipment.cover');
    Route::delete('/equipment/{equipment}', [EquipmentController::class, 'destroy'])->whereNumber('equipment')->name('equipment.destroy');
});

// EquipmentCategory module — the reference *lean* module (no files, with Log)
// and the owner of the demo Equipment relation. Same per-request gating shape
// as Equipment (module:equipment_category). Literal segments (export, bulk/*,
// trash) before the numeric {equipmentCategory} catch-all.
Route::middleware('module:equipment_category')->group(function (): void {
    Route::get('/equipment-categories', [EquipmentCategoryController::class, 'index'])->name('equipment-categories.index');
    Route::post('/equipment-categories', [EquipmentCategoryController::class, 'store'])->name('equipment-categories.store');
    Route::get('/equipment-categories/export', [EquipmentCategoryController::class, 'export'])->name('equipment-categories.export');
    Route::post('/equipment-categories/bulk/delete', [EquipmentCategoryController::class, 'bulkDestroy'])->name('equipment-categories.bulk.delete');
    Route::get('/equipment-categories/trash', [EquipmentCategoryController::class, 'trash'])->name('equipment-categories.trash');
    Route::post('/equipment-categories/trash/{id}/restore', [EquipmentCategoryController::class, 'restore'])->whereNumber('id')->name('equipment-categories.trash.restore');
    Route::delete('/equipment-categories/trash/{id}', [EquipmentCategoryController::class, 'forceDelete'])->whereNumber('id')->name('equipment-categories.trash.forceDelete');

    Route::get('/equipment-categories/{equipmentCategory}/live-row', [EquipmentCategoryController::class, 'liveRow'])->whereNumber('equipmentCategory')->name('equipment-categories.live-row');
    Route::get('/equipment-categories/{equipmentCategory}', [EquipmentCategoryController::class, 'show'])->whereNumber('equipmentCategory')->name('equipment-categories.show');
    Route::put('/equipment-categories/{equipmentCategory}', [EquipmentCategoryController::class, 'update'])->whereNumber('equipmentCategory')->name('equipment-categories.update');
    Route::delete('/equipment-categories/{equipmentCategory}', [EquipmentCategoryController::class, 'destroy'])->whereNumber('equipmentCategory')->name('equipment-categories.destroy');
});

// Branch module — the Phase 1 organisational foundation: the workspace's
// physical offices (Malé / Hulhumalé / Villingili) with assigned staff and a
// manager. Lean module (no file area, with Log), gated per-request by the
// `module:branch` middleware like every other module. Literal sub-segments
// (live-row, archive, activate, staff, manager) ride under the numeric
// {branch} binding, which is constrained with whereNumber so it never
// swallows them.
Route::middleware('module:branch')->group(function (): void {
    Route::get('/branches', [BranchController::class, 'index'])->name('branches.index');
    Route::post('/branches', [BranchController::class, 'store'])->name('branches.store');

    Route::get('/branches/{branch}/live-row', [BranchController::class, 'liveRow'])->whereNumber('branch')->name('branches.live-row');
    Route::get('/branches/{branch}', [BranchController::class, 'show'])->whereNumber('branch')->name('branches.show');
    Route::put('/branches/{branch}', [BranchController::class, 'update'])->whereNumber('branch')->name('branches.update');
    Route::patch('/branches/{branch}/archive', [BranchController::class, 'archive'])->whereNumber('branch')->name('branches.archive');
    Route::patch('/branches/{branch}/activate', [BranchController::class, 'activate'])->whereNumber('branch')->name('branches.activate');
    Route::delete('/branches/{branch}', [BranchController::class, 'destroy'])->whereNumber('branch')->name('branches.destroy');

    Route::post('/branches/{branch}/staff', [BranchController::class, 'assignStaff'])->whereNumber('branch')->name('branches.staff.store');
    Route::delete('/branches/{branch}/staff/{user}', [BranchController::class, 'removeStaff'])->whereNumber('user')->name('branches.staff.destroy');
    Route::patch('/branches/{branch}/manager', [BranchController::class, 'setManager'])->whereNumber('branch')->name('branches.manager.update');

    // Branch location coverage (Phase 01 geography): which islands a branch
    // operationally covers. Index is a JSON read for later phases' branch
    // recommendation; attach/detach follow the staff-assignment access model
    // (manage branches). Same {branch} binding safety as above.
    Route::get('/branches/{branch}/service-areas', [BranchServiceAreaController::class, 'index'])->whereNumber('branch')->name('branches.service-areas.index');
    Route::post('/branches/{branch}/service-areas', [BranchServiceAreaController::class, 'store'])->whereNumber('branch')->name('branches.service-areas.store');
    Route::delete('/branches/{branch}/service-areas/{island}', [BranchServiceAreaController::class, 'destroy'])->whereNumber('branch')->whereNumber('island')->name('branches.service-areas.destroy');
});

// Owner Profiles (Phase R1) — the Property Owner identity records,
// workspace-scoped (AD-03) with the identity document in the encrypted
// registry (AD-05). Viewing needs `view owner profiles`; creating/editing
// needs `manage owner profiles` or self-ownership; lifecycle transitions
// (verify/suspend) and soft delete are manage-permission actions through
// the ProfileLifecycle service. The sensitive ID/payout payload never
// leaves the backend without `view owner sensitive data`, and every reveal
// writes a `sensitive_access` audit entry. Route-model binding resolves
// under the active workspace; the controller 404s any other workspace's
// profile by its own workspace_id.
Route::middleware('module:owner_profile')->group(function (): void {
    Route::get('/owners', [OwnerProfileController::class, 'index'])->name('owners.index');
    Route::post('/owners', [OwnerProfileController::class, 'store'])->name('owners.store');
    Route::get('/owners/{ownerProfile}', [OwnerProfileController::class, 'show'])
        ->whereNumber('ownerProfile')->name('owners.show');
    Route::put('/owners/{ownerProfile}', [OwnerProfileController::class, 'update'])
        ->whereNumber('ownerProfile')->name('owners.update');
    Route::post('/owners/{ownerProfile}/verify', [OwnerProfileController::class, 'verify'])
        ->whereNumber('ownerProfile')->name('owners.verify');
    Route::post('/owners/{ownerProfile}/suspend', [OwnerProfileController::class, 'suspend'])
        ->whereNumber('ownerProfile')->name('owners.suspend');
    Route::delete('/owners/{ownerProfile}', [OwnerProfileController::class, 'destroy'])
        ->whereNumber('ownerProfile')->name('owners.destroy');
});

// Client Profiles (Phase R1) — the Client / Tenant rental records. Same
// shape as owners; `manage client profiles` is the front-desk intake
// permission (Receptionist + Staff hold it). verify/block drive the
// lifecycle; creation/update provision the default preference row.
Route::middleware('module:client_profile')->group(function (): void {
    Route::get('/clients', [ClientProfileController::class, 'index'])->name('clients.index');
    Route::post('/clients', [ClientProfileController::class, 'store'])->name('clients.store');
    Route::get('/clients/{clientProfile}', [ClientProfileController::class, 'show'])
        ->whereNumber('clientProfile')->name('clients.show');
    Route::put('/clients/{clientProfile}', [ClientProfileController::class, 'update'])
        ->whereNumber('clientProfile')->name('clients.update');
    Route::post('/clients/{clientProfile}/verify', [ClientProfileController::class, 'verify'])
        ->whereNumber('clientProfile')->name('clients.verify');
    Route::post('/clients/{clientProfile}/block', [ClientProfileController::class, 'block'])
        ->whereNumber('clientProfile')->name('clients.block');
    Route::delete('/clients/{clientProfile}', [ClientProfileController::class, 'destroy'])
        ->whereNumber('clientProfile')->name('clients.destroy');
});

// Properties module (Phase R2 property foundation) — the ST-01
// registration workflow and the approved-property surface. Gated
// per-request by `module:properties` like every other module. Staff need
// `view/manage/verify properties` per the access matrix; owners work on
// their OWN registrations through their workspace-scoped profile
// (identity-based self-service, no properties permission). Route-model
// binding resolves under the active workspace; foreign workspaces 404 by
// the row's own workspace_id.
Route::middleware('module:properties')->group(function (): void {
    // Registrations (draft → submitted → under_review → …).
    Route::get('/property-registrations', [PropertyRegistrationController::class, 'index'])
        ->name('property-registrations.index');
    Route::post('/property-registrations', [PropertyRegistrationController::class, 'store'])
        ->name('property-registrations.store');
    Route::get('/property-registrations/{propertyRegistration}', [PropertyRegistrationController::class, 'show'])
        ->whereNumber('propertyRegistration')->name('property-registrations.show');
    Route::put('/property-registrations/{propertyRegistration}', [PropertyRegistrationController::class, 'update'])
        ->whereNumber('propertyRegistration')->name('property-registrations.update');
    Route::delete('/property-registrations/{propertyRegistration}', [PropertyRegistrationController::class, 'destroy'])
        ->whereNumber('propertyRegistration')->name('property-registrations.destroy');

    Route::post('/property-registrations/{propertyRegistration}/submit', [PropertyRegistrationController::class, 'submit'])
        ->whereNumber('propertyRegistration')->name('property-registrations.submit');
    Route::post('/property-registrations/{propertyRegistration}/review', [PropertyRegistrationController::class, 'review'])
        ->whereNumber('propertyRegistration')->name('property-registrations.review');
    Route::post('/property-registrations/{propertyRegistration}/approve', [PropertyRegistrationController::class, 'approve'])
        ->whereNumber('propertyRegistration')->name('property-registrations.approve');
    Route::post('/property-registrations/{propertyRegistration}/reject', [PropertyRegistrationController::class, 'reject'])
        ->whereNumber('propertyRegistration')->name('property-registrations.reject');
    Route::post('/property-registrations/{propertyRegistration}/request-changes', [PropertyRegistrationController::class, 'requestChanges'])
        ->whereNumber('propertyRegistration')->name('property-registrations.request-changes');
    Route::post('/property-registrations/{propertyRegistration}/withdraw', [PropertyRegistrationController::class, 'withdraw'])
        ->whereNumber('propertyRegistration')->name('property-registrations.withdraw');

    // Approved properties + their units and gallery metadata.
    Route::get('/properties', [PropertyController::class, 'index'])->name('properties.index');
    Route::get('/properties/{property}', [PropertyController::class, 'show'])
        ->whereNumber('property')->name('properties.show');
    Route::put('/properties/{property}', [PropertyController::class, 'update'])
        ->whereNumber('property')->name('properties.update');
    Route::patch('/properties/{property}/operational-status', [PropertyController::class, 'updateOperationalStatus'])
        ->whereNumber('property')->name('properties.operational-status');
    Route::delete('/properties/{property}', [PropertyController::class, 'destroy'])
        ->whereNumber('property')->name('properties.destroy');

    Route::post('/properties/{property}/units', [PropertyUnitController::class, 'store'])
        ->whereNumber('property')->name('properties.units.store');
    Route::put('/properties/{property}/units/{unit}', [PropertyUnitController::class, 'update'])
        ->whereNumber('property')->whereNumber('unit')->name('properties.units.update');
    Route::delete('/properties/{property}/units/{unit}', [PropertyUnitController::class, 'destroy'])
        ->whereNumber('property')->whereNumber('unit')->name('properties.units.destroy');

    Route::post('/properties/{property}/media', [PropertyMediaController::class, 'store'])
        ->whereNumber('property')->name('properties.media.store');
    Route::put('/properties/{property}/media/{media}', [PropertyMediaController::class, 'update'])
        ->whereNumber('property')->whereNumber('media')->name('properties.media.update');
    Route::patch('/properties/{property}/media/{media}/primary', [PropertyMediaController::class, 'setPrimary'])
        ->whereNumber('property')->whereNumber('media')->name('properties.media.primary');
    Route::delete('/properties/{property}/media/{media}', [PropertyMediaController::class, 'destroy'])
        ->whereNumber('property')->whereNumber('media')->name('properties.media.destroy');

    // Entity file tree (FileOwner contract): deeds, verification papers,
    // photos — the property owns the files; property_media rows are the
    // gallery metadata over them.
    Route::get('/properties/{property}/files', [EntityFileController::class, 'index'])
        ->whereNumber('property')->name('properties.files.index');
    Route::post('/properties/{property}/files', [EntityFileController::class, 'store'])
        ->whereNumber('property')->name('properties.files.store');
});

// Listings module (H3.1 — Phase W3): the ST-02 publication surface for
// staff (branch-scoped via BranchAccess) and the authenticated CLIENT
// discovery read (D-4: the public marketplace stays descoped — this is an
// authenticated surface riding the R3 searchable rules). Route-model
// binding resolves under the active workspace; foreign workspaces 404.
Route::middleware('module:listings')->group(function (): void {
    Route::get('/marketplace', [ClientListingController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('listings.client.index');
    Route::get('/marketplace/{propertyListing}', [ClientListingController::class, 'show'])
        ->whereNumber('propertyListing')
        ->middleware('throttle:60,1')
        ->name('listings.client.show');

    Route::get('/listings', [ListingController::class, 'index'])
        ->name('listings.index');
    Route::get('/listings/{propertyListing}', [ListingController::class, 'show'])
        ->whereNumber('propertyListing')->name('listings.show');
    Route::get('/listings/{propertyListing}/history', [ListingController::class, 'statusHistory'])
        ->whereNumber('propertyListing')->name('listings.history');
    Route::post('/listings/{propertyListing}/publish', [ListingController::class, 'publish'])
        ->whereNumber('propertyListing')->middleware('throttle:30,1')->name('listings.publish');
    Route::post('/listings/{propertyListing}/suspend', [ListingController::class, 'suspend'])
        ->whereNumber('propertyListing')->middleware('throttle:30,1')->name('listings.suspend');
    Route::post('/listings/{propertyListing}/withdraw', [ListingController::class, 'withdraw'])
        ->whereNumber('propertyListing')->middleware('throttle:30,1')->name('listings.withdraw');
});

// Workspace-Admin — manage the members of the active workspace. `role:Admin`
// resolves against the team id set by ResolveWorkspace, so it means
// "Admin on THIS workspace" (not platform admin).
Route::middleware('workspace.admin')->prefix('members')->name('members.')->group(function () {
    Route::get('/', [WorkspaceMembersController::class, 'index'])->name('index');
    Route::get('/{user}/live-row', [WorkspaceMembersController::class, 'liveRow'])->name('live-row');
    Route::post('/', [WorkspaceMembersController::class, 'store'])->name('store');
    Route::patch('/{user}/role', [WorkspaceMembersController::class, 'setRole'])->name('setRole');
    Route::delete('/{user}', [WorkspaceMembersController::class, 'destroy'])->name('destroy');

    // Email invitations: invite an address (existing user or not) to join.
    Route::post('/invitations', [WorkspaceInvitationController::class, 'store'])->name('invitations.store');
    Route::delete('/invitations/{invitation}', [WorkspaceInvitationController::class, 'destroy'])
        ->whereNumber('invitation')->name('invitations.destroy');
});

// Workspace-Admin — per-workspace module-feature overrides (files / log). The
// platform default lives in /admin/modules (super admin); this lets a workspace
// admin diverge from it for their own workspace only.
Route::middleware('workspace.admin')->prefix('settings/modules')->name('settings.modules.')->group(function () {
    Route::get('/', [WorkspaceModuleController::class, 'edit'])->name('edit');
    Route::patch('/{module}', [WorkspaceModuleController::class, 'update'])->whereNumber('module')->name('update');
    Route::delete('/{module}', [WorkspaceModuleController::class, 'reset'])->whereNumber('module')->name('reset');
});

/*
|--------------------------------------------------------------------------
| W1 — Acquisition (module:acquisition)
| per docs/architecture/http-backend-plan/01-ACQUISITION-HTTP.md §B.
| The BLOCKED `PATCH /matches/{propertyMatch}/status` route is intentionally
| absent (no service writer for PropertyMatch follow-up status).
|--------------------------------------------------------------------------
*/
Route::middleware('module:acquisition')->group(function (): void {
    Route::get('/inquiries', [InquiryController::class, 'index'])->name('inquiries.index');
    Route::post('/inquiries', [InquiryController::class, 'store'])
        ->middleware('throttle:30,1')->name('inquiries.store');
    Route::get('/inquiries/{clientInquiry}', [InquiryController::class, 'show'])
        ->whereNumber('clientInquiry')->name('inquiries.show');
    Route::post('/inquiries/{clientInquiry}/identify', [InquiryController::class, 'identify'])
        ->whereNumber('clientInquiry')->middleware('throttle:30,1')->name('inquiries.identify');
    Route::post('/inquiries/{clientInquiry}/assign', [InquiryController::class, 'assign'])
        ->whereNumber('clientInquiry')->middleware('throttle:30,1')->name('inquiries.assign');
    Route::post('/inquiries/{clientInquiry}/progress', [InquiryController::class, 'progress'])
        ->whereNumber('clientInquiry')->middleware('throttle:30,1')->name('inquiries.progress');
    Route::post('/inquiries/{clientInquiry}/close', [InquiryController::class, 'close'])
        ->whereNumber('clientInquiry')->middleware('throttle:30,1')->name('inquiries.close');

    Route::post('/matches/run', [MatchController::class, 'run'])
        ->middleware('throttle:10,1')->name('matches.run');
    Route::get('/matches', [MatchController::class, 'index'])->name('matches.index');
    Route::get('/matches/{propertyMatch}', [MatchController::class, 'show'])
        ->whereNumber('propertyMatch')->name('matches.show');

    Route::get('/applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::get('/applications/{rentalApplication}', [ApplicationController::class, 'show'])
        ->whereNumber('rentalApplication')->name('applications.show');
    Route::post('/applications/{rentalApplication}/review', [ApplicationController::class, 'review'])
        ->whereNumber('rentalApplication')->middleware('throttle:30,1')->name('applications.review');
    Route::post('/applications/{rentalApplication}/request-information', [ApplicationController::class, 'requestInformation'])
        ->whereNumber('rentalApplication')->middleware('throttle:30,1')->name('applications.request-information');
    Route::post('/applications/{rentalApplication}/resume-review', [ApplicationController::class, 'resumeReview'])
        ->whereNumber('rentalApplication')->middleware('throttle:30,1')->name('applications.resume-review');
    Route::post('/applications/{rentalApplication}/approve', [ApplicationController::class, 'approve'])
        ->whereNumber('rentalApplication')->middleware('throttle:30,1')->name('applications.approve');
    Route::post('/applications/{rentalApplication}/reject', [ApplicationController::class, 'reject'])
        ->whereNumber('rentalApplication')->middleware('throttle:30,1')->name('applications.reject');
    Route::post('/applications/{rentalApplication}/withdraw', [ApplicationController::class, 'withdraw'])
        ->whereNumber('rentalApplication')->middleware('throttle:30,1')->name('applications.withdraw');

    Route::get('/my/applications', [ClientApplicationController::class, 'index'])->name('applications.client.index');
    Route::post('/my/applications', [ClientApplicationController::class, 'store'])
        ->middleware('throttle:30,1')->name('applications.client.store');
    Route::get('/my/applications/{rentalApplication}', [ClientApplicationController::class, 'show'])
        ->whereNumber('rentalApplication')->name('applications.client.show');
    Route::post('/my/applications/{rentalApplication}/withdraw', [ClientApplicationController::class, 'withdraw'])
        ->whereNumber('rentalApplication')->middleware('throttle:30,1')->name('applications.client.withdraw');
});

/*
|--------------------------------------------------------------------------
| W2 — Viewings (rides `module:acquisition`; no viewings module row).
| per docs/architecture/http-backend-plan/02-VIEWINGS-HTTP.md §B.
| The BLOCKED client portal routes (/my/viewings*) are intentionally absent
| (no identity policy methods exist yet).
|--------------------------------------------------------------------------
*/
Route::middleware('module:acquisition')->group(function (): void {
    Route::get('/owner/viewing-insights', [OwnerInsightsController::class, 'show'])
        ->name('viewings.owner-insights');

    Route::get('/viewings', [ViewingController::class, 'index'])->name('viewings.index');
    Route::post('/viewings', [ViewingController::class, 'store'])
        ->middleware('throttle:30,1')->name('viewings.store');
    Route::get('/viewings/{viewing}', [ViewingController::class, 'show'])
        ->whereNumber('viewing')->name('viewings.show');
    Route::post('/viewings/{viewing}/confirm', [ViewingController::class, 'confirm'])
        ->whereNumber('viewing')->middleware('throttle:30,1')->name('viewings.confirm');
    Route::post('/viewings/{viewing}/reschedule', [ViewingController::class, 'reschedule'])
        ->whereNumber('viewing')->middleware('throttle:30,1')->name('viewings.reschedule');
    Route::post('/viewings/{viewing}/assign-escort', [ViewingController::class, 'assignEscort'])
        ->whereNumber('viewing')->middleware('throttle:30,1')->name('viewings.assign-escort');
    Route::post('/viewings/{viewing}/complete', [ViewingController::class, 'complete'])
        ->whereNumber('viewing')->middleware('throttle:30,1')->name('viewings.complete');
    Route::post('/viewings/{viewing}/feedback', [ViewingController::class, 'recordFeedback'])
        ->whereNumber('viewing')->middleware('throttle:30,1')->name('viewings.feedback');
    Route::post('/viewings/{viewing}/cancel', [ViewingController::class, 'cancel'])
        ->whereNumber('viewing')->middleware('throttle:30,1')->name('viewings.cancel');
    Route::post('/viewings/{viewing}/no-show', [ViewingController::class, 'noShow'])
        ->whereNumber('viewing')->middleware('throttle:30,1')->name('viewings.no-show');
});

/*
|--------------------------------------------------------------------------
| W3 — Leases (module:leases)
| per docs/architecture/http-backend-plan/03-LEASES-HTTP.md §B.
| Portal renewal/termination request actions are BLOCKED (no service).
|--------------------------------------------------------------------------
*/
Route::middleware('module:leases')->group(function (): void {
    Route::get('/leases', [LeaseController::class, 'index'])->name('leases.index');
    Route::post('/leases', [LeaseController::class, 'store'])
        ->middleware('throttle:30,1')->name('leases.store');
    Route::get('/leases/{lease}', [LeaseController::class, 'show'])
        ->whereNumber('lease')->name('leases.show');
    Route::get('/leases/{lease}/history', [LeaseController::class, 'history'])
        ->whereNumber('lease')->name('leases.history');
    Route::post('/leases/{lease}/approve', [LeaseController::class, 'approve'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.approve');
    Route::post('/leases/{lease}/revise', [LeaseController::class, 'revise'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.revise');
    Route::post('/leases/{lease}/send-for-signatures', [LeaseController::class, 'sendForSignatures'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.send');
    Route::post('/leases/{lease}/contract', [LeaseController::class, 'regenerateContract'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.contract');
    Route::post('/leases/{lease}/activate', [LeaseController::class, 'activate'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.activate');
    Route::post('/leases/{lease}/terminate', [LeaseController::class, 'terminate'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.terminate');
    Route::post('/leases/{lease}/cancel', [LeaseController::class, 'cancel'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.cancel');
    Route::post('/leases/{lease}/renew', [LeaseController::class, 'renew'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('leases.renew');
    Route::get('/leases/{lease}/documents/{leaseDocument}', [LeaseDocumentController::class, 'show'])
        ->whereNumber('lease')->whereNumber('leaseDocument')->name('leases.documents.show');
    Route::get('/leases/{lease}/documents/{leaseDocument}/download', [LeaseDocumentController::class, 'download'])
        ->whereNumber('lease')->whereNumber('leaseDocument')->name('leases.documents.download');
    Route::post('/leases/{lease}/documents/{leaseDocument}/signatures/{leaseSignature}/sign', [LeaseSignatureController::class, 'sign'])
        ->whereNumber('lease')->whereNumber('leaseDocument')->whereNumber('leaseSignature')
        ->middleware('throttle:30,1')->name('leases.signatures.sign');
    Route::post('/leases/{lease}/documents/{leaseDocument}/signatures/{leaseSignature}/decline', [LeaseSignatureController::class, 'decline'])
        ->whereNumber('lease')->whereNumber('leaseDocument')->whereNumber('leaseSignature')
        ->middleware('throttle:30,1')->name('leases.signatures.decline');

    Route::get('/my/leases', [LeaseController::class, 'clientIndex'])->name('leases.client.index');
    Route::get('/my/leases/{lease}', [LeaseController::class, 'clientShow'])
        ->whereNumber('lease')->name('leases.client.show');
});

/*
|--------------------------------------------------------------------------
| W4 — Finance (module:finance)
| per docs/architecture/http-backend-plan/04-FINANCE-HTTP.md §B.
| The OPEN/BLOCKED `POST /finance/payments/{payment}/reverse` route is
| intentionally absent (reversal permission decision pending).
|--------------------------------------------------------------------------
*/
Route::middleware('module:finance')->group(function (): void {
    Route::get('/finance/rent-schedules', [RentScheduleController::class, 'index'])->name('finance.rent-schedules.index');
    Route::get('/finance/rent-schedules/{rentSchedule}', [RentScheduleController::class, 'show'])
        ->whereNumber('rentSchedule')->name('finance.rent-schedules.show');

    Route::get('/finance/payments', [PaymentController::class, 'index'])->name('finance.payments.index');
    Route::get('/finance/payments/{payment}', [PaymentController::class, 'show'])
        ->whereNumber('payment')->name('finance.payments.show');
    Route::post('/leases/{lease}/payments', [PaymentController::class, 'store'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('finance.payments.store');
    Route::post('/finance/payments/{payment}/allocate', [PaymentController::class, 'allocate'])
        ->whereNumber('payment')->middleware('throttle:30,1')->name('finance.payments.allocate');
    Route::post('/finance/payment-allocations/{paymentAllocation}/reverse', [PaymentAllocationController::class, 'reverse'])
        ->whereNumber('paymentAllocation')->middleware('throttle:30,1')->name('finance.allocations.reverse');

    Route::get('/finance/security-deposits', [SecurityDepositController::class, 'index'])->name('finance.deposits.index');
    Route::get('/finance/security-deposits/{securityDeposit}', [SecurityDepositController::class, 'show'])
        ->whereNumber('securityDeposit')->name('finance.deposits.show');
    Route::post('/finance/security-deposits/{securityDeposit}/movements', [SecurityDepositController::class, 'recordMovement'])
        ->whereNumber('securityDeposit')->middleware('throttle:30,1')->name('finance.deposits.movements');
    Route::post('/finance/security-deposits/{securityDeposit}/refund', [SecurityDepositController::class, 'refund'])
        ->whereNumber('securityDeposit')->middleware('throttle:30,1')->name('finance.deposits.refund');

    Route::get('/finance/management-fees', [ManagementFeeController::class, 'index'])->name('finance.fees.index');
    Route::get('/finance/management-fees/{managementFee}', [ManagementFeeController::class, 'show'])
        ->whereNumber('managementFee')->name('finance.fees.show');
    Route::post('/leases/{lease}/fees', [ManagementFeeController::class, 'calculate'])
        ->whereNumber('lease')->middleware('throttle:30,1')->name('finance.fees.calculate');
    Route::post('/finance/management-fees/{managementFee}/void', [ManagementFeeController::class, 'void'])
        ->whereNumber('managementFee')->middleware('throttle:30,1')->name('finance.fees.void');

    Route::get('/finance/owner-payouts', [OwnerPayoutController::class, 'index'])->name('finance.payouts.index');
    Route::get('/finance/owner-payouts/{ownerPayout}', [OwnerPayoutController::class, 'show'])
        ->whereNumber('ownerPayout')->name('finance.payouts.show');
    Route::post('/finance/owner-payouts/{ownerPayout}/approve', [OwnerPayoutController::class, 'approve'])
        ->whereNumber('ownerPayout')->middleware('throttle:30,1')->name('finance.payouts.approve');
    Route::post('/finance/owner-payouts/{ownerPayout}/mark-paid', [OwnerPayoutController::class, 'markPaid'])
        ->whereNumber('ownerPayout')->middleware('throttle:30,1')->name('finance.payouts.mark-paid');
    Route::post('/finance/owner-payouts/{ownerPayout}/void', [OwnerPayoutController::class, 'void'])
        ->whereNumber('ownerPayout')->middleware('throttle:30,1')->name('finance.payouts.void');
    Route::post('/finance/owner-payouts/{ownerPayout}/statement', [OwnerPayoutController::class, 'generateStatement'])
        ->whereNumber('ownerPayout')->middleware('throttle:10,1')->name('finance.payouts.statement');

    Route::get('/my/finance/schedules', [ClientFinanceController::class, 'schedules'])->name('finance.client.schedules.index');
    Route::get('/my/finance/payments', [ClientFinanceController::class, 'payments'])->name('finance.client.payments.index');
    Route::get('/my/finance/payments/{payment}', [ClientFinanceController::class, 'paymentShow'])
        ->whereNumber('payment')->name('finance.client.payments.show');
    Route::get('/my/finance/deposit', [ClientFinanceController::class, 'deposit'])->name('finance.client.deposit.show');

    Route::get('/owner/finance/payouts', [OwnerFinanceController::class, 'payouts'])->name('finance.owner.payouts.index');
    Route::get('/owner/finance/payouts/{ownerPayout}', [OwnerFinanceController::class, 'payoutShow'])
        ->whereNumber('ownerPayout')->name('finance.owner.payouts.show');
    Route::get('/owner/finance/payouts/{ownerPayout}/statement', [OwnerFinanceController::class, 'statementDownload'])
        ->whereNumber('ownerPayout')->name('finance.owner.payouts.statement.download');
});

/*
|--------------------------------------------------------------------------
| W5 — Maintenance (module:maintenance)
| per docs/architecture/http-backend-plan/05-MAINTENANCE-HTTP.md §B.
| The portal reopen route keeps the documented OPEN caveat: the controller
| must restrict it to the reporter/portal party (service does not assert
| the actor role).
|--------------------------------------------------------------------------
*/
Route::middleware('module:maintenance')->group(function (): void {
    Route::get('/maintenance-requests', [MaintenanceRequestController::class, 'index'])->name('maintenance.index');
    Route::post('/maintenance-requests', [MaintenanceRequestController::class, 'store'])
        ->middleware('throttle:30,1')->name('maintenance.store');
    Route::get('/maintenance-requests/{maintenanceRequest}', [MaintenanceRequestController::class, 'show'])
        ->whereNumber('maintenanceRequest')->name('maintenance.show');
    Route::post('/maintenance-requests/{maintenanceRequest}/triage', [MaintenanceRequestController::class, 'triage'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.triage');
    Route::post('/maintenance-requests/{maintenanceRequest}/assign', [MaintenanceRequestController::class, 'assign'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.assign');
    Route::post('/maintenance-requests/{maintenanceRequest}/progress', [MaintenanceRequestController::class, 'progress'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.progress');
    Route::post('/maintenance-requests/{maintenanceRequest}/resolve', [MaintenanceRequestController::class, 'resolve'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.resolve');
    Route::post('/maintenance-requests/{maintenanceRequest}/reopen', [MaintenanceRequestController::class, 'reopen'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.reopen');
    Route::post('/maintenance-requests/{maintenanceRequest}/close', [MaintenanceRequestController::class, 'close'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.close');
    Route::post('/maintenance-requests/{maintenanceRequest}/cancel', [MaintenanceRequestController::class, 'cancel'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.cancel');
    Route::post('/maintenance-requests/{maintenanceRequest}/visibility', [MaintenanceRequestController::class, 'visibility'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.visibility');
    Route::post('/maintenance-requests/{maintenanceRequest}/costs', [MaintenanceCostController::class, 'store'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.costs.store');
    Route::post('/maintenance-costs/{maintenanceCost}/approve', [MaintenanceCostController::class, 'approve'])
        ->whereNumber('maintenanceCost')->middleware('throttle:30,1')->name('maintenance.costs.approve');

    Route::get('/my/maintenance-requests', [ClientMaintenanceController::class, 'index'])->name('maintenance.client.index');
    Route::post('/my/maintenance-requests', [ClientMaintenanceController::class, 'store'])
        ->middleware('throttle:30,1')->name('maintenance.client.store');
    Route::get('/my/maintenance-requests/{maintenanceRequest}', [ClientMaintenanceController::class, 'show'])
        ->whereNumber('maintenanceRequest')->name('maintenance.client.show');
    Route::post('/my/maintenance-requests/{maintenanceRequest}/close', [ClientMaintenanceController::class, 'close'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.client.close');
    Route::post('/my/maintenance-requests/{maintenanceRequest}/reopen', [ClientMaintenanceController::class, 'reopen'])
        ->whereNumber('maintenanceRequest')->middleware('throttle:30,1')->name('maintenance.client.reopen');
});
