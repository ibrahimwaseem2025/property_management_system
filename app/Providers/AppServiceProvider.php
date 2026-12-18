<?php

namespace App\Providers;

use App\Domains\Access\Models\Permission;
use App\Domains\Access\Models\Role;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Policies\ClientInquiryPolicy;
use App\Domains\Acquisition\Policies\PropertyMatchPolicy;
use App\Domains\Acquisition\Policies\RentalApplicationPolicy;
use App\Domains\Branches\Models\Branch;
use App\Domains\Chat\Models\Conversation;
use App\Domains\Chat\Models\Message;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\EquipmentCategory\Models\EquipmentCategory;
use App\Domains\Files\Models\CompanyFileLink;
use App\Domains\Files\Models\FileItem;
use App\Domains\Files\Models\FileShare;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\PaymentAllocation;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Finance\Policies\ManagementFeePolicy;
use App\Domains\Finance\Policies\OwnerPayoutPolicy;
use App\Domains\Finance\Policies\PaymentAllocationPolicy;
use App\Domains\Finance\Policies\PaymentPolicy;
use App\Domains\Finance\Policies\RentSchedulePolicy;
use App\Domains\Finance\Policies\SecurityDepositPolicy;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Policies\LeasePolicy;
use App\Domains\Leases\Services\GotenbergContractPdfEngine;
use App\Domains\Leases\Services\LocalContractPdfEngine;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Policies\ListingPolicy;
use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Policies\MaintenanceCostPolicy;
use App\Domains\Maintenance\Policies\MaintenanceRequestPolicy;
use App\Domains\Modules\Services\ModuleRegistry;
use App\Domains\Notifications\Models\DeliveryLog;
use App\Domains\Notifications\Policies\DeliveryLogPolicy;
use App\Domains\Operations\Models\Activity;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Policies\PropertyPolicy;
use App\Domains\Users\Models\PersonalAccessToken;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Policies\ViewingPolicy;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Point Sanctum at our subclass so personal access tokens resolve via
        // the model's pinned (vestigial) central connection.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Current-workspace context. A singleton so the resolving middleware
        // and the BelongsToWorkspace global scope read the same active
        // workspace for the request.
        $this->app->singleton(WorkspaceContext::class);

        // Module registry. A singleton so route gating and the Inertia share
        // read the enabled-map once per request (and a toggle's forget() is seen
        // by both).
        $this->app->singleton(ModuleRegistry::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Models now live in app/Domains/*/Models, but their factories stay
        // flat in database/factories (Database\Factories\<Name>Factory). The
        // default resolver would look for Database\Factories\Domains\...\Factory,
        // so map every model to its basename factory instead.
        Factory::guessFactoryNamesUsing(
            fn (string $modelName): string => 'Database\\Factories\\'.class_basename($modelName).'Factory'
        );

        // Pin a polymorphic morph map. The KEYS are the historical
        // `App\Models\*` class strings already stored in every `*_type` column
        // (file_items.owner_type, media.model_type, activity_log.subject/causer,
        // model_has_roles/permissions.model_type, notifications.notifiable_type,
        // personal_access_tokens.tokenable_type). Keeping the keys stable means
        // `getMorphClass()` keeps returning those exact strings even after the
        // model classes move into app/Domains/* — so existing rows resolve with
        // zero data backfill. When a model moves, only update its VALUE below.
        // Phase R2 — model policy for the approved-property surface
        // (PermissionPolicy-style checks + the workspace assertBelongs
        // backstop). Controllers pass the resolved tenant explicitly.
        Gate::policy(Property::class, PropertyPolicy::class);

        // Phase R3 — the listing surface (same deny-by-default pattern;
        // owner self-read rides ListingPolicy::viewOwn via profile ownership).
        Gate::policy(PropertyListing::class, ListingPolicy::class);

        // Phase R4 — the acquisition surfaces (inquiry queue, match queue,
        // application pipeline; the client self-read rides
        // RentalApplicationPolicy::viewOwn via profile ownership).
        Gate::policy(ClientInquiry::class, ClientInquiryPolicy::class);
        Gate::policy(PropertyMatch::class, PropertyMatchPolicy::class);
        Gate::policy(RentalApplication::class, RentalApplicationPolicy::class);

        // Phase R5 — viewings ride the acquisition module; the owner's read
        // is the anonymised OwnerInsightsQuery aggregates, not raw rows.
        Gate::policy(Viewing::class, ViewingPolicy::class);

        // Phase R6 — the lease surface: staff permissions + owner/client
        // self-service signing via LeasePolicy (own lease, own signature row).
        Gate::policy(Lease::class, LeasePolicy::class);

        // Phase R7 — the finance surfaces (BR-76: recording/management is
        // Specialist/Branch-Manager grade; BR-74: deposit refunds ride the
        // approve gate; BR-77: owner/client self-service is identity-based).
        Gate::policy(RentSchedule::class, RentSchedulePolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(PaymentAllocation::class, PaymentAllocationPolicy::class);
        Gate::policy(SecurityDeposit::class, SecurityDepositPolicy::class);
        Gate::policy(ManagementFee::class, ManagementFeePolicy::class);
        Gate::policy(OwnerPayout::class, OwnerPayoutPolicy::class);

        // Phase R8 — the maintenance surface (ST-07): staff permissions on
        // the request (view/manage + costs lane), identity-based portal
        // self-service; delivery logs are staff/admin read.
        Gate::policy(MaintenanceRequest::class, MaintenanceRequestPolicy::class);
        Gate::policy(MaintenanceCost::class, MaintenanceCostPolicy::class);
        Gate::policy(DeliveryLog::class, DeliveryLogPolicy::class);

        // Phase R6 — the contract PDF engine seam: Gotenberg (the kit's
        // own converter) in production; the deterministic local engine in
        // local/test environments — the committed seeder walk exercises
        // the REAL generator and must never depend on a network service.
        // Per-test fakes still win (a later bind replaces this one).
        $this->app->bind(
            ContractPdfEngine::class,
            $this->app->environment('local', 'testing')
                ? LocalContractPdfEngine::class
                : GotenbergContractPdfEngine::class,
        );

        Relation::morphMap([
            'App\\Models\\User' => User::class,
            // KEY stays the historical `App\Models\Tenant` string already stored
            // in `*_type` columns (e.g. file_items.owner_type for company files);
            // only the VALUE moved from Tenant to the renamed Workspace model.
            'App\\Models\\Tenant' => Workspace::class,
            'App\\Models\\FileItem' => FileItem::class,
            'App\\Models\\FileShare' => FileShare::class,
            'App\\Models\\CompanyFileLink' => CompanyFileLink::class,
            'App\\Models\\Conversation' => Conversation::class,
            'App\\Models\\Message' => Message::class,
            'App\\Models\\Role' => Role::class,
            'App\\Models\\Permission' => Permission::class,
            // New domain entities use a clean alias from day one (no legacy
            // FQCN to preserve). New file-owning modules add a line here.
            'equipment' => Equipment::class,
            // Owns no files, but still aliased so its activity-log subjects and
            // /admin/modules record counts resolve via the morph map.
            'equipment_category' => EquipmentCategory::class,
            // Organisational foundation (Phase 1) — aliased for the same
            // reasons as equipment_category: activity-log subjects + module
            // record counts. Owns no files.
            'branch' => Branch::class,
            // Phase 2 profiles — aliased so activity-log subjects (log names
            // `owner_profile` / `client_profile`) and /admin/modules record
            // counts resolve via the morph map. Owns no files.
            'owner_profile' => OwnerProfile::class,
            'client_profile' => ClientProfile::class,
            // Phase R2 property foundation — activity-log subjects +
            // /admin/modules record counts; `property` is a FileOwner
            // (documents ride the kit file system), `property_registration`
            // is the submission workflow record.
            'property' => Property::class,
            'property_registration' => PropertyRegistration::class,
            // Phase R3 listings — activity-log subjects (log name
            // `property_listing`) + /admin/modules record counts. Owns no
            // files (the gallery stays with the property).
            'property_listing' => PropertyListing::class,
            // Phase R4 acquisition — the inquiry queue (the module's primary
            // record-count subject) and the application pipeline
            // (`rental_application` is the future file/document alias).
            'client_inquiry' => ClientInquiry::class,
            'rental_application' => RentalApplication::class,
            'property_match' => PropertyMatch::class,
            // Phase R5 viewings — activity-log subjects (log name `viewing`).
            'viewing' => Viewing::class,
            // Phase R6 leases — activity-log subjects + the module record
            // counts; `lease` is a FileOwner (contract PDFs ride file_items).
            'lease' => Lease::class,
            // Phase R7 finance — activity-log subjects + the module record
            // counts; `owner_payout` is a FileOwner (AR-13 statements ride
            // file_items).
            'owner_payout' => OwnerPayout::class,
            // Phase R8 maintenance — activity-log subjects + the module
            // record counts; `maintenance_request` is a FileOwner (the
            // UC-17 report photos ride file_items). The mediated-chat
            // context alias rides the same map.
            'maintenance_request' => MaintenanceRequest::class,
        ]);

        // Generate absolute URLs from APP_URL rather than the request Host
        // header. Behind nginx/php-fpm the bundled fastcgi_params forward
        // `$host` (not `$http_host`), which drops the port — so redirects and
        // signed links would lose `:8120` when the app runs on a non-80 host
        // port. Pinning the root to APP_URL is both correct here and immune to
        // Host-header poisoning of password-reset / signed URLs.
        if (is_string($appUrl = config('app.url')) && $appUrl !== '') {
            URL::forceRootUrl($appUrl);

            if (str_starts_with($appUrl, 'https://')) {
                URL::forceScheme('https');
            }
        }

        // Catch N+1 queries at their source. We intentionally leave
        // preventSilentlyDiscardingAttributes + preventAccessingMissingAttributes
        // disabled — they surface too many legitimate patterns (partial
        // selects, dynamic attributes) that would derail existing code.
        // Production stays permissive regardless, so a stray unknown attribute
        // never takes the site down in the field.
        Model::preventLazyLoading(! $this->app->isProduction());

        // Stamp the active workspace on every activity_log row. Without this,
        // workspace-scoped dashboards that filter activity by "members of
        // this workspace" would leak rows from other workspaces the same
        // users belong to (a user who's Admin on A and User on B would see
        // B's actions on A's dashboard). Null workspace_id is preserved for
        // genuine central-only events (password reset, profile edit from
        // the picker page, etc.).
        //
        // Escape hatch: callers that fire a deliberately platform-level
        // event while tenancy happens to be initialized can opt out with
        // `activity()->withProperties(['central' => true])->log(...)` — we
        // skip the stamp and leave `workspace_id` null so the row remains in
        // "all central activity" (workspace_id IS NULL) queries.
        Activity::creating(function (Activity $activity): void {
            // `properties` is a Collection cast by Spatie Activitylog (can be
            // null when no properties were set).
            if ((bool) ($activity->properties?->get('central', false) ?? false)) {
                return;
            }

            $tenancy = app(WorkspaceContext::class);
            if ($activity->workspace_id === null && $tenancy->check()) {
                $activity->workspace_id = $tenancy->id();
            }
        });

        // Authenticated users visiting guest-only pages (/login, /register, ...)
        // land on the tenant landing page, which dispatches them into their
        // workspace (or renders the picker for admins / multi-tenant users).
        RedirectIfAuthenticated::redirectUsing(fn () => route('app.landing'));

        Gate::define('viewPulse', function ($user = null) {
            return $user !== null && $user->isSuperAdmin();
        });

        Gate::define('viewLogViewer', function ($user = null) {
            return $user !== null && $user->isSuperAdmin();
        });

        // Grantable platform capability: edit transactional email content (all
        // locales) from the dashboard. Backed by a column, not Spatie (see
        // User::hasPlatformPermission). SuperAdmins pass via Gate::before below.
        Gate::define('manage email templates', function ($user = null) {
            return $user !== null && $user->hasPlatformPermission('manage_email_templates');
        });

        // SuperAdmin bypass: `Gate::before` runs before every ability check
        // (Spatie permission gates included), so a SuperAdmin clears workspace-
        // scoped `can('upload files')` / `can('manage workspace users')` checks
        // even when they enter a workspace they hold no membership role on.
        // Returning `null` falls through to normal resolution for everyone else.
        Gate::before(function ($user, $ability) {
            if ($user !== null && $user->isSuperAdmin()) {
                return true;
            }

            return null;
        });

        // Laravel's default /up route dispatches DiagnosingHealth before it
        // returns 200 — failing a listener flips the response to 500. Hook
        // in a DB ping (and Redis when Redis is the cache/queue driver) so
        // /up is a real dependency probe, not just "PHP booted".
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::connection()->getPdo();

            if (in_array('redis', [(string) config('cache.default'), (string) config('queue.default'), (string) config('session.driver')], true)) {
                Redis::connection()->ping();
            }
        });
    }
}
