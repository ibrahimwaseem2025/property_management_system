<?php

declare(strict_types=1);

use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Services\ReferenceAllocator;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R2 — workspace_sequences + the ReferenceAllocator service.
 *
 * The allocator is the race-free source of every human reference the system
 * issues (property codes here; leases/payments/payouts in later phases).
 * The invariants under test: per-(workspace, type) monotonic counter, never
 * decremented, gaps acceptable, prefix composition, lazy row creation
 * survives the unique-violation race, and the counter update is atomic
 * (a concurrent-style interleaved bump is never lost).
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->other = Workspace::factory()->create();
});

it('allocates a monotonic sequence per workspace and type', function () {
    $allocator = app(ReferenceAllocator::class);

    $first = $allocator->allocate($this->workspace, 'property', 'H4R-ML-');
    $second = $allocator->allocate($this->workspace, 'property', 'H4R-ML-');
    $third = $allocator->allocate($this->workspace, 'property', 'H4R-ML-');

    expect($first->value)->toBe(1)
        ->and($second->value)->toBe(2)
        ->and($third->value)->toBe(3)
        ->and($first->reference)->toBe('H4R-ML-00001')
        ->and($second->reference)->toBe('H4R-ML-00002')
        ->and($third->reference)->toBe('H4R-ML-00003');
});

it('keeps sequences independent across workspaces and types', function () {
    $allocator = app(ReferenceAllocator::class);

    $a1 = $allocator->allocate($this->workspace, 'property', 'H4R-ML-');
    $allocator->allocate($this->workspace, 'property', 'H4R-ML-');
    $b1 = $allocator->allocate($this->other, 'property', 'H4R-HM-');
    $listing = $allocator->allocate($this->workspace, 'listing', 'H4R-L-');

    expect($b1->value)->toBe(1)
        ->and($listing->value)->toBe(1)
        ->and($b1->reference)->toBe('H4R-HM-00001')
        ->and($listing->reference)->toBe('H4R-L-00001')
        ->and($a1->workspace_id)->toBe($this->workspace->id);
});

it('is unique per (workspace, sequence_type) at the database level', function () {
    DB::table('workspace_sequences')->insert([
        'workspace_id' => $this->workspace->id,
        'sequence_type' => 'property',
        'prefix' => 'H4R-ML-',
        'current_value' => 7,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // A duplicate row for the same (workspace, type) is physically impossible.
    expect(fn () => DB::table('workspace_sequences')->insert([
        'workspace_id' => $this->workspace->id,
        'sequence_type' => 'property',
        'prefix' => 'X-',
        'current_value' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('survives the lazy-create race: concurrent-style first allocations share one row', function () {
    $allocator = app(ReferenceAllocator::class);

    $first = $allocator->allocate($this->workspace, 'lease', 'H4R-LS-');

    // A concurrent-style second allocator starting inside its own transaction
    // (simulating the interleaving) must reuse the existing row, not die on
    // the UNIQUE(workspace_id, sequence_type) violation.
    $raced = DB::transaction(fn () => app(ReferenceAllocator::class)->allocate($this->workspace, 'lease', 'H4R-LS-'));

    expect($raced->value)->toBe($first->value + 1)
        ->and(DB::table('workspace_sequences')->count())->toBe(1);
});

it('never loses an increment when the counter was bumped between reads', function () {
    $allocator = app(ReferenceAllocator::class);
    $allocator->allocate($this->workspace, 'payment', 'H4R-PY-'); // value = 1

    // An interleaved writer bumps the counter to 5 (e.g. an import or a
    // parallel worker); the next allocation must resume from 6, not 2 —
    // the allocator's UPDATE ... SET current_value = current_value + 1 is
    // a single atomic statement, never a read-then-write of a stale value.
    DB::table('workspace_sequences')
        ->where('workspace_id', $this->workspace->id)
        ->where('sequence_type', 'payment')
        ->update(['current_value' => 5]);

    $next = $allocator->allocate($this->workspace, 'payment', 'H4R-PY-');

    expect($next->value)->toBe(6);
});

it('sustains a long allocation run with strictly unique references', function () {
    $allocator = app(ReferenceAllocator::class);

    $refs = [];
    for ($i = 0; $i < 50; $i++) {
        $refs[] = $allocator->allocate($this->workspace, 'property', 'H4R-ML-')->reference;
    }

    expect($refs)->each->toBeString()
        ->and(count(array_unique($refs)))->toBe(50)
        ->and($refs[0])->toBe('H4R-ML-00001')
        ->and($refs[49])->toBe('H4R-ML-00050');
});

it('rejects an unknown sequence type', function () {
    app(ReferenceAllocator::class)->allocate($this->workspace, 'bitcoin', 'X-');
})->throws(AllocationFailed::class);

it('rejects an empty prefix', function () {
    app(ReferenceAllocator::class)->allocate($this->workspace, 'property', '');
})->throws(AllocationFailed::class);

it('never decrements and never burns a reference the consumer rolled back', function () {
    $allocator = app(ReferenceAllocator::class);
    $first = $allocator->allocate($this->workspace, 'application', 'H4R-AP-');

    // The consumer "fails" after allocation (its own transaction rolls back
    // a property insert). The allocator joined that transaction, so the
    // increment rolls back with it — no phantom burn, the same value is
    // cleanly re-issued to the next successful consumer. The allocator
    // itself never writes a lower counter value (never decremented).
    try {
        DB::transaction(function () use ($allocator): void {
            $allocator->allocate($this->workspace, 'application', 'H4R-AP-');
            throw new RuntimeException('consumer failed');
        });
    } catch (RuntimeException) {
        // expected
    }

    $next = $allocator->allocate($this->workspace, 'application', 'H4R-AP-');

    expect($next->value)->toBe($first->value + 1);
});
