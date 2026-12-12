<?php

declare(strict_types=1);

namespace App\Domains\Property\Services;

use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;

/**
 * ReferenceAllocator — race-free allocation of per-workspace human
 * references (property codes in R2; lease/payment/payout references in the
 * later phases that need them).
 *
 * Mechanics (FINAL-INTEGRATED-SCHEMA §2.1.1):
 *  - The counter row is created lazily; two racing first allocations
 *    converge through a bounded unique-violation retry (UNIQUE
 *    (workspace_id, sequence_type) is the referee).
 *  - The increment is a SINGLE atomic statement
 *    (`UPDATE … SET current_value = current_value + 1`, Laravel's
 *    increment()) — never a read-then-write of a stale value, on both
 *    PostgreSQL (row lock) and SQLite (serialised writers).
 *  - The allocator joins the caller's transaction: a consumer that rolls
 *    back takes its increment with it (no phantom burn) — the same value
 *    is cleanly re-issued to the next allocation. Gaps are otherwise
 *    acceptable; the counter is never decremented.
 */
class ReferenceAllocator
{
    /** Bounded retry budget for the lazy-create race. */
    private const MAX_ATTEMPTS = 5;

    private const NUMBER_WIDTH = 5;

    /**
     * Allocate the next value of a workspace's sequence and compose the
     * padded human reference (`H4R-ML-00001` style).
     *
     * @param  Workspace|int  $workspace  the owning workspace (model or id)
     * @param  SequenceType|string  $type  the reference kind (validated against the approved vocabulary)
     * @param  string  $prefix  composed reference prefix, e.g. `H4R-ML-`
     *
     * @throws AllocationFailed unknown type, empty/oversized prefix, or an unrecoverable race
     */
    public function allocate(Workspace|int $workspace, SequenceType|string $type, string $prefix): AllocatedReference
    {
        $sequenceType = $type instanceof SequenceType ? $type : SequenceType::tryFrom($type);

        if ($sequenceType === null) {
            throw new AllocationFailed("Unknown sequence type '{$type}'.");
        }

        if (trim($prefix) === '' || mb_strlen($prefix) > 20) {
            throw new AllocationFailed('The reference prefix must be 1–20 characters.');
        }

        $workspaceId = $workspace instanceof Workspace ? $workspace->id : $workspace;

        $attempt = 0;
        while (true) {
            $attempt++;

            try {
                $this->ensureRow($workspaceId, $sequenceType, $prefix);

                // One atomic statement — no read-then-write window.
                $updated = WorkspaceSequence::query()
                    ->withoutGlobalScope('workspace')
                    ->where('workspace_id', $workspaceId)
                    ->where('sequence_type', $sequenceType->value)
                    ->increment('current_value');

                if ($updated !== 1) {
                    throw new AllocationFailed("Sequence '{$sequenceType->value}' vanished mid-allocation.");
                }

                $value = (int) WorkspaceSequence::query()
                    ->withoutGlobalScope('workspace')
                    ->where('workspace_id', $workspaceId)
                    ->where('sequence_type', $sequenceType->value)
                    ->value('current_value');

                return new AllocatedReference(
                    workspace_id: $workspaceId,
                    type: $sequenceType->value,
                    value: $value,
                    reference: $prefix.str_pad((string) $value, self::NUMBER_WIDTH, '0', STR_PAD_LEFT),
                );
            } catch (AllocationFailed $exception) {
                // The row vanished mid-allocation (never in practice — the
                // row's workspace cascade is the only deleter); no retry.
                throw $exception;
            } catch (QueryException $exception) {
                // The lazy-create race: another writer inserted the row
                // between our existence check and our insert. Retry bounded.
                if (! $this->isUniqueViolation($exception) || $attempt >= self::MAX_ATTEMPTS) {
                    throw new AllocationFailed(
                        "Could not allocate a '{$sequenceType->value}' reference after {$attempt} attempt(s): "
                        .$exception->getMessage(),
                        previous: $exception,
                    );
                }
            }
        }
    }

    /**
     * Insert the counter row when it does not exist yet (INSERT-level race
     * resolved by the caller's retry against the UNIQUE constraint).
     */
    private function ensureRow(int $workspaceId, SequenceType $type, string $prefix): void
    {
        $exists = WorkspaceSequence::query()
            ->withoutGlobalScope('workspace')
            ->where('workspace_id', $workspaceId)
            ->where('sequence_type', $type->value)
            ->exists();

        if ($exists) {
            return;
        }

        WorkspaceSequence::query()->withoutGlobalScope('workspace')->create([
            'workspace_id' => $workspaceId,
            'sequence_type' => $type->value,
            'prefix' => $prefix,
            'current_value' => 0,
        ]);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return str_contains($exception->getMessage(), 'UNIQUE')
            || str_contains($exception->getMessage(), 'unique')
            || $exception->getCode() === '23505';
    }
}
