<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Branches\Models\Branch;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Models\Payment;
use App\Domains\Leases\Models\Lease;
use App\Domains\Notifications\Notifications\PaymentRecordedNotification;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Services\AllocatedReference;
use App\Domains\Property\Services\ReferenceAllocator;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * PaymentRecorder — the ONLY writer of the append-only cash ledger
 * (ADR-009 option B, BR-71, NFR-D01). Every row is inserted exactly once:
 * there is no update method and no delete method on this service, the
 * model throws on both, and the arch rules keep the rest of the app out
 * of the write lane. Corrections are NEW rows — a reversal against its
 * parent (whose allocations are soft-reversed in the same transaction) or
 * a refund.
 *
 * Receipt numbers come from the R2 workspace-sequence allocator —
 * race-free and transaction-bound (a rolled-back recording re-issues its
 * increment cleanly). The external reference de-duplicates per method:
 * the friendly 422 rides on top of the DB's partial unique index.
 *
 * Authorization: BR-76 — recording is for Specialist/Branch-Manager-grade
 * staff of the lease's branch. The policy grants `record payments`
 * workspace-wide; the branch check is the service's (the recorder must be
 * assigned to the lease's branch) until UD-01 widens the gate.
 */
class PaymentRecorder
{
    public function __construct(
        private readonly ReferenceAllocator $allocator,
        private readonly AllocationService $allocations,
    ) {}

    /**
     * Record a receipt (or an explicit refund row) and return it. The
     * caller allocates through AllocationService — recording and
     * allocation are separate audit steps.
     *
     * @param  array{
     *     amount: string|float|int,
     *     method: PaymentMethod|string,
     *     paidAt: string,
     *     type?: PaymentType,
     *     externalReference?: string|null,
     *     notes?: string|null,
     *     proofFileItemId?: int|null,
     * }  $data
     *
     * @throws ValidationException zero/negative amount, unknown method, a
     *                             duplicate (method, external_reference)
     * @throws AuthorizationException when the
     *                                recorder is not on the lease's branch
     */
    public function record(Lease $lease, User $recorder, array $data): Payment
    {
        $this->assertRecorderOnLeaseBranch($lease, $recorder);

        $type = $data['type'] ?? PaymentType::Payment;
        $amount = (string) $data['amount'];
        $method = $data['method'] instanceof PaymentMethod ? $data['method'] : PaymentMethod::tryFrom((string) $data['method']);

        if ($method === null) {
            throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
        }

        if ((float) $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A payment amount must be greater than zero.']);
        }

        $externalReference = $data['externalReference'] ?? null;

        try {
            /** @var Payment $payment */
            $payment = DB::transaction(function () use ($lease, $recorder, $amount, $method, $type, $externalReference, $data): Payment {
                $receipt = $this->allocateReceipt($lease->workspace_id, $lease->branch);

                /** @var Payment $created */
                $created = Payment::query()->create([
                    'workspace_id' => $lease->workspace_id,
                    'branch_id' => $lease->branch_id,
                    'lease_id' => $lease->id,
                    'client_profile_id' => $lease->client_profile_id,
                    'receipt_number' => $receipt->reference,
                    'type' => $type,
                    'amount' => $amount,
                    'method' => $method,
                    'external_reference' => $externalReference !== null && trim($externalReference) !== '' ? $externalReference : null,
                    'paid_at' => $data['paidAt'],
                    'parent_payment_id' => null,
                    'recorded_by_user_id' => $recorder->id,
                    'proof_file_item_id' => $data['proofFileItemId'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ]);

                return $created;
            });
        } catch (QueryException $exception) {
            // The DB's partial unique index is the final referee for the
            // (workspace, method, external_reference) de-dup. SQLite's
            // violation message names the COLUMNS, PostgreSQL's the index.
            if ($externalReference !== null
                && (str_contains($exception->getMessage(), 'payments_external_reference_dedup')
                    || (str_contains($exception->getMessage(), 'UNIQUE constraint failed')
                        && str_contains($exception->getMessage(), 'external_reference')))) {
                throw ValidationException::withMessages([
                    'externalReference' => 'A payment with this external reference has already been recorded for this method.',
                ]);
            }

            throw $exception;
        }

        // BR-85: a recorded receipt is announced — the client hears their
        // receipt confirmation, the owner hears money arrived for their
        // property (never naming the tenant). AFTER the transaction: a
        // notification failure must not roll the ledger back.
        if ($type === PaymentType::Payment) {
            $this->notifyPaymentRecorded($lease, $payment, $recorder);
        }

        return $payment;
    }

    /**
     * BR-85 — announce a recorded receipt to the client and the owner
     * (excluding the recorder). The delivery itself is logged by the
     * delivery-logged mail channel.
     */
    private function notifyPaymentRecorded(Lease $lease, Payment $payment, User $recorder): void
    {
        $recipients = collect();

        $recipients->push($lease->clientProfile->user_id);
        $recipients->push($lease->ownerProfile->user_id);

        $recipients = $recipients
            ->unique()
            ->reject(fn ($userId): bool => (int) $userId === (int) $recorder->id)
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $users = User::query()->whereIn('id', $recipients->all())->get();

        if ($users->isNotEmpty()) {
            Notification::send($users, new PaymentRecordedNotification(
                $lease,
                $payment->receipt_number,
                $payment->amount,
                $payment->paid_at->toDateString(),
            ));
        }
    }

    /**
     * Correct a receipt: a NEW reversal row pointing at the original —
     * which itself is never touched — plus the soft-reversal of every
     * active allocation in the same transaction, so the derived schedule
     * statuses fall back truthfully (BR-73).
     *
     * @throws ValidationException the row is not a plain receipt, or was already reversed
     */
    public function reverse(Payment $payment, User $manager, string $reason): Payment
    {
        if ($payment->type !== PaymentType::Payment) {
            throw ValidationException::withMessages(['type' => 'Only a plain receipt can be reversed.']);
        }

        $alreadyReversed = Payment::query()
            ->where('parent_payment_id', $payment->id)
            ->where('type', PaymentType::Reversal->value)
            ->exists();

        if ($alreadyReversed) {
            throw ValidationException::withMessages(['parent' => 'This receipt has already been reversed.']);
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reversal requires a reason.']);
        }

        $reversal = DB::transaction(function () use ($payment, $manager, $reason): Payment {
            $receipt = $this->allocateReceipt($payment->workspace_id, $payment->branch);

            /** @var Payment $row */
            $row = Payment::query()->create([
                'workspace_id' => $payment->workspace_id,
                'branch_id' => $payment->branch_id,
                'lease_id' => $payment->lease_id,
                'client_profile_id' => $payment->client_profile_id,
                'receipt_number' => $receipt->reference,
                'type' => PaymentType::Reversal,
                'amount' => $payment->amount,
                'method' => $payment->method,
                'external_reference' => null,
                'paid_at' => now()->toDateString(),
                'parent_payment_id' => $payment->id,
                'recorded_by_user_id' => $manager->id,
                'notes' => $reason,
            ]);

            $this->allocations->reverseAllForPayment($payment, $manager, $reason);

            return $row;
        });

        return $reversal;
    }

    /**
     * The last receipt recorded for a lease (statement/test convenience).
     */
    public function lastReceipt(Lease $lease): ?Payment
    {
        /** @var Payment|null $last */
        $last = Payment::query()
            ->where('lease_id', $lease->id)
            ->where('type', PaymentType::Payment->value)
            ->orderByDesc('id')
            ->first();

        return $last;
    }

    /**
     * The workspace-sequential receipt number — race-free (R2 allocator
     * mechanics) and transaction-bound.
     *
     * @throws AllocationFailed unrecoverable race
     */
    private function allocateReceipt(Workspace|int $workspace, ?Branch $branch): AllocatedReference
    {
        $segments = (array) config('properties.reference.branch_segments', []);
        $segment = $branch !== null
            ? ($segments[$branch->slug]
                ?? mb_strtoupper(mb_substr($branch->slug, 0, (int) config('properties.reference.segment_fallback_length', 2))))
            : 'XX';

        return $this->allocator->allocate(
            $workspace,
            SequenceType::Payment,
            (string) config('finance.reference.receipt_prefix', 'RCP-').$segment.'-',
        );
    }

    private function assertRecorderOnLeaseBranch(Lease $lease, User $recorder): void
    {
        if ($recorder->isSuperAdmin()) {
            return;
        }

        $onBranch = $recorder->branches()
            ->where('branches.id', $lease->branch_id)
            ->where('branches.workspace_id', $lease->workspace_id)
            ->exists();

        if (! $onBranch) {
            throw new AuthorizationException(
                'Payments can only be recorded by staff of the lease\'s branch (BR-76).',
            );
        }
    }
}
