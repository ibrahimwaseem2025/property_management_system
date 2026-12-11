<?php

declare(strict_types=1);

use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase R1 — structured client preferences (blueprint §6.4): the ONLY input
 * the R4 matching engine may read. One default row per client (partial
 * unique, enforced on both engines), optional named saved searches, and the
 * preferred-location pivots. BR-15: criteria can never contain sex or date
 * of birth — asserted statically against the schema and the model.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->user = User::factory()->create();
    $this->profile = ClientProfile::factory()->for($this->user)->create([
        'workspace_id' => $this->workspace->id,
    ]);
});

// ── Default-row uniqueness ───────────────────────────────────────────────────

it('keeps exactly one default preference row per client (partial unique index)', function () {
    $first = ClientPreference::factory()->default()->create([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $this->profile->id,
    ]);

    expect(fn () => DB::table('client_preferences')->insert([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $this->profile->id,
        'is_default' => true,
        'currency' => 'MVR',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // A second client is unaffected.
    $otherProfile = ClientProfile::factory()->for(User::factory()->create())->create([
        'workspace_id' => $this->workspace->id,
    ]);
    $other = ClientPreference::factory()->default()->create([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $otherProfile->id,
    ]);

    expect($other->is_default)->toBeTrue()
        ->and(ClientPreference::query()->where('is_default', true)->count())->toBe(2);
});

it('allows additional named (non-default) saved searches', function () {
    ClientPreference::factory()->default()->create([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $this->profile->id,
    ]);

    $named = ClientPreference::factory()->create([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $this->profile->id,
        'preference_name' => 'City studio',
        'max_budget' => 12000,
    ]);

    expect($named->preference_name)->toBe('City studio')
        ->and(ClientPreference::query()->where('client_profile_id', $this->profile->id)->count())->toBe(2);
});

it('carries the workspace anchor on client_preferences', function () {
    $preference = ClientPreference::factory()->default()->create([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $this->profile->id,
    ]);

    // Inserting a row for the same client but claiming another workspace
    // breaks the composite FK (workspace_id, client_profile_id) →
    // client_profiles(workspace_id, id): physically impossible to scope a
    // preference outside its profile's workspace.
    expect(fn () => DB::table('client_preferences')->insert([
        'workspace_id' => Workspace::factory()->create()->id,
        'client_profile_id' => $this->profile->id,
        'is_default' => false,
        'currency' => 'MVR',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect($preference->exists())->toBeTrue();
});

// ── Preference pivots ────────────────────────────────────────────────────────

it('attaches preferred islands, local areas and property types through the pivots', function () {
    $atoll = \App\Domains\Geography\Models\Atoll::factory()->create(['name' => 'Kaafu', 'code' => 'K']);
    $island = \App\Domains\Geography\Models\Island::factory()->create(['atoll_id' => $atoll->id, 'name' => 'Malé']);
    $area = \App\Domains\Geography\Models\LocalArea::factory()->create(['island_id' => $island->id, 'name' => 'Henveiru']);
    $type = \App\Domains\Property\Models\PropertyType::factory()->create(['code' => 'apartment', 'name' => 'Apartment']);

    $this->profile->preferredIslands()->attach($island->id);
    $this->profile->preferredLocalAreas()->attach($area->id);
    $this->profile->preferredPropertyTypes()->attach($type->id);

    expect($this->profile->preferredIslands()->pluck('islands.name')->all())->toBe(['Malé'])
        ->and($this->profile->preferredLocalAreas()->pluck('local_areas.name')->all())->toBe(['Henveiru'])
        ->and($this->profile->preferredPropertyTypes()->pluck('property_types.code')->all())->toBe(['apartment'])
        // Reverse lookups (matching in R4).
        ->and($island->clientProfiles()->pluck('client_profiles.id')->all())->toBe([$this->profile->id]);
});

it('prevents duplicate pivot entries via the composite primary keys', function () {
    $island = \App\Domains\Geography\Models\Island::factory()->create(['atoll_id' => \App\Domains\Geography\Models\Atoll::factory()->create()->id, 'name' => 'Malé']);

    $this->profile->preferredIslands()->attach($island->id);

    expect(fn () => DB::table('client_preferred_islands')->insert([
        'client_profile_id' => $this->profile->id,
        'island_id' => $island->id,
        'created_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('cascades pivot rows when the client profile is deleted', function () {
    $island = \App\Domains\Geography\Models\Island::factory()->create(['atoll_id' => \App\Domains\Geography\Models\Atoll::factory()->create()->id, 'name' => 'Malé']);
    $type = \App\Domains\Property\Models\PropertyType::factory()->create(['code' => 'house', 'name' => 'House']);

    $this->profile->preferredIslands()->attach($island->id);
    $this->profile->preferredPropertyTypes()->attach($type->id);
    $preference = ClientPreference::factory()->default()->create([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $this->profile->id,
    ]);

    // Soft-deleting the profile keeps everything (RESTRICT-style history).
    $this->profile->delete();

    expect(DB::table('client_preferred_islands')->where('client_profile_id', $this->profile->id)->count())->toBe(1)
        ->and(DB::table('client_preferences')->where('client_profile_id', $this->profile->id)->count())->toBe(1);

    // Hard-deleting (only possible with the pivots' CASCADE once the FK
    // restrict is bypassed by forceDestroy internals) — exercised at the
    // pivot level: deleting the pivot rows directly is the CASCADE contract
    // the schema ships. The profile hard-delete itself is RESTRICTed by the
    // preference row, so drop the preference first to prove the CASCADE on
    // the pure pivots.
    DB::table('client_preferences')->where('id', $preference->id)->delete();
    DB::table('client_profiles')->where('id', $this->profile->id)->delete();

    expect(DB::table('client_preferred_islands')->where('client_profile_id', $this->profile->id)->count())->toBe(0)
        ->and(DB::table('client_preferred_property_types')->where('client_profile_id', $this->profile->id)->count())->toBe(0);
});

it('cascades pivot rows when the referenced geography row is deleted', function () {
    $island = \App\Domains\Geography\Models\Island::factory()->create(['atoll_id' => \App\Domains\Geography\Models\Atoll::factory()->create()->id, 'name' => 'Malé']);
    $this->profile->preferredIslands()->attach($island->id);

    $island->delete();

    expect(DB::table('client_preferred_islands')->where('island_id', $island->id)->count())->toBe(0);
});

// ── BR-15 — matching criteria can never read protected demographics ──────────

it('never carries sex or date of birth in the preference criteria (BR-15)', function () {
    // Schema level: no such columns exist anywhere in the preference layer.
    foreach (['client_preferences', 'client_preferred_islands', 'client_preferred_local_areas', 'client_preferred_property_types'] as $table) {
        $columns = Schema::getColumnListing($table);
        expect($columns)->each->not->toBeIn(['sex', 'gender', 'date_of_birth']);
    }

    // Model level: not fillable, not cast, not exposed by matchingCriteria().
    $model = new ClientPreference;
    $forbidden = ['sex', 'gender', 'date_of_birth'];
    expect(array_intersect($forbidden, array_merge($model->getFillable(), array_keys($model->getCasts()))))->toBe([])
        ->and(array_intersect($forbidden, array_keys($model->matchingCriteriaShape())))->toBe([]);
});

it('exposes preference criteria that the matching engine may read', function () {
    $preference = ClientPreference::factory()->default()->create([
        'workspace_id' => $this->workspace->id,
        'client_profile_id' => $this->profile->id,
        'min_bedrooms' => 1,
        'max_bedrooms' => 2,
        'max_budget' => 25000,
        'furnished_preference' => 'unfurnished',
    ]);

    $criteria = $preference->matchingCriteria();

    expect($criteria)->toHaveKeys(['min_bedrooms', 'max_bedrooms', 'min_budget', 'max_budget', 'furnished_preference', 'currency', 'preferred_island_ids', 'preferred_local_area_ids', 'preferred_property_type_ids'])
        ->and($criteria['max_budget'])->toEqual('25000.00');
});
