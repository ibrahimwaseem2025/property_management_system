<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Controllers;

use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Policies\OwnerPayoutPolicy;
use App\Domains\Finance\Services\OwnerStatementPayload;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * W4 — the OWNER portal finance surface: identity-based `viewOwn` reads
 * ONLY (BR-77). The payload is the anonymised OwnerStatementPayload
 * (ADR-011) and nothing else — never raw `owner_payout_items`, never
 * lease/client identity, never another owner's payout.
 *
 * The statement download rides the payout's `statement_file_item_id`
 * through the EXISTING file authorization (FileItemPolicy::download →
 * OwnerPayout::canViewFiles allows the payout's own owner); a payout
 * with no statement file is a 404.
 */
final class OwnerFinanceController extends Controller
{
    private const PER_PAGE = 25;

    public function payouts(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $payouts = OwnerPayout::query()
            ->whereIn('owner_profile_id', $this->ownOwnerProfileIds($user, $workspace))
            ->orderByDesc('owner_payouts.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Finance/Owner/PayoutsIndex', [
            'payouts' => [
                'data' => collect($payouts->items())->map(fn (OwnerPayout $row): array => $this->row($row)),
                'current_page' => $payouts->currentPage(),
                'last_page' => $payouts->lastPage(),
                'total' => $payouts->total(),
                'per_page' => $payouts->perPage(),
            ],
        ]);
    }

    public function payoutShow(Request $request, OwnerPayout $ownerPayout): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        // Identity-based read: another owner's payout is a 404.
        abort_unless((new OwnerPayoutPolicy)->viewOwn($user, $ownerPayout, $workspace), 404);

        // The ONLY owner-facing shape — the strict anonymisation whitelist.
        return Inertia::render('Finance/Owner/PayoutShow', [
            'statement' => OwnerStatementPayload::for($ownerPayout),
        ]);
    }

    public function statementDownload(Request $request, OwnerPayout $ownerPayout): BinaryFileResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new OwnerPayoutPolicy)->viewOwn($user, $ownerPayout, $workspace), 404);

        // No statement generated (yet) — there is no resource to serve.
        abort_if($ownerPayout->statement_file_item_id === null, 404);

        $file = $ownerPayout->statementFileItem;
        abort_if($file === null, 404);

        // The existing file authorization: the payout's own owner passes
        // via OwnerPayout::canViewFiles (BR-77 owner self-read).
        Gate::forUser($user)->authorize('download', [$file, $workspace]);

        $media = $file->getFirstMedia('file');
        abort_if($media === null, 404);

        return response()->download($media->getPath(), $media->file_name);
    }

    /**
     * The owner's OWN payout fields — no branch internals, no lease/client
     * identity. The detailed numbers ride the anonymised statement
     * payload on the show page.
     *
     * @return array<string, mixed>
     */
    private function row(OwnerPayout $row): array
    {
        return [
            'id' => $row->id,
            'payout_reference' => $row->payout_reference,
            'period_month' => $row->period_month->format('Y-m'),
            'status' => $row->status->value,
            'gross_rent' => $row->gross_rent,
            'fees_total' => $row->fees_total,
            'net_amount' => $row->net_amount,
            'approved_at' => $row->approved_at?->toDateString(),
            'paid_at' => $row->paid_at?->toDateString(),
            'has_statement' => $row->statement_file_item_id !== null,
        ];
    }

    /**
     * @return list<int>
     */
    private function ownOwnerProfileIds(User $user, Workspace $workspace): array
    {
        return OwnerProfile::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->pluck('id')
            ->all();
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }
}
