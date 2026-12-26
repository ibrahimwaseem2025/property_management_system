<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Controllers;

use App\Domains\Leases\Exceptions\InvalidLeaseTransition;
use App\Domains\Leases\Http\Requests\DeclineSignatureRequest;
use App\Domains\Leases\Http\Requests\SignLeaseRequest;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Policies\LeaseSignaturePolicy;
use App\Domains\Leases\Services\SignatureService;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * W3 — the SIGNATURE surface: sign / decline a party's OWN signature row
 * (identity-gated by LeaseSignaturePolicy::sign — staff cannot sign on a
 * party's behalf, the service re-asserts the identity match). The evidence
 * payload (method / typed name / drawn PNG / consent version) is mapped to
 * SignatureService's camelCase keys; ip_address + user_agent are injected
 * server-side. SignatureService is the ONLY writer of the evidence columns.
 */
final class LeaseSignatureController extends Controller
{
    use BroadcastsResourceChanges;

    public function sign(SignLeaseRequest $request, Lease $lease, LeaseDocument $leaseDocument, LeaseSignature $leaseSignature, SignatureService $service): RedirectResponse
    {
        [$user, $workspace] = $this->bootstrap($request, $lease, $leaseDocument, $leaseSignature);

        $data = $request->validated();

        try {
            $service->sign($leaseSignature, $user, [
                'method' => $data['method'],
                'typedName' => $data['typed_name'] ?? null,
                'drawnPng' => $data['drawn_png'] ?? null,
                'ipAddress' => $request->ip(),
                'userAgent' => (string) $request->userAgent(),
                'consentTextVersion' => $data['consent_text_version'] ?? null,
            ]);
        } catch (InvalidLeaseTransition $exception) {
            // Identity/proxy, lease-state and hash tamper-guard refusals are
            // business validation failures (422), never server errors.
            throw ValidationException::withMessages([
                'signature' => $exception->getMessage(),
            ]);
        }

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.signed'));
    }

    public function decline(DeclineSignatureRequest $request, Lease $lease, LeaseDocument $leaseDocument, LeaseSignature $leaseSignature, SignatureService $service): RedirectResponse
    {
        [$user, $workspace] = $this->bootstrap($request, $lease, $leaseDocument, $leaseSignature);

        $reason = (string) $request->validated()['reason'];

        try {
            $service->decline($leaseSignature, $user, $reason);
        } catch (InvalidLeaseTransition $exception) {
            throw ValidationException::withMessages([
                'signature' => $exception->getMessage(),
            ]);
        }

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.declined'));
    }

    /**
     * The shared chain: workspace → nested-binding guards (document belongs
     * to the lease, signature belongs to the document) → the OWN-ROW policy
     * (mismatched ids and foreign rows are a 404, never a leak).
     *
     * @return array{0: User, 1: Workspace}
     */
    private function bootstrap(Request $request, Lease $lease, LeaseDocument $leaseDocument, LeaseSignature $leaseSignature): array
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((int) $leaseDocument->lease_id === (int) $lease->id, 404);
        abort_unless(
            (int) $leaseSignature->lease_document_id === (int) $leaseDocument->id
            && (int) $leaseSignature->lease_id === (int) $lease->id,
            404,
        );
        abort_unless((new LeaseSignaturePolicy)->sign($user, $leaseSignature, $workspace), 404);

        return [$user, $workspace];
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
