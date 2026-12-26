<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Controllers;

use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Policies\LeaseDocumentPolicy;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * W3 — the lease DOCUMENT surface: the versioned contract records (show)
 * and the authorized download through the document's FileItem (the kit-file
 * media conventions — never a raw storage path). Authorization is
 * LeaseDocumentPolicy (staff-with-branch or lease party).
 */
final class LeaseDocumentController extends Controller
{
    public function show(Request $request, Lease $lease, LeaseDocument $leaseDocument): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertDocument($user, $workspace, $lease, $leaseDocument);

        return Inertia::render('Leases/DocumentShow', [
            'lease' => ['id' => $lease->id, 'lease_reference' => $lease->lease_reference],
            'document' => [
                'id' => $leaseDocument->id,
                'document_version' => $leaseDocument->document_version,
                'document_type' => $leaseDocument->document_type->value,
                'document_hash' => $leaseDocument->document_hash,
                'is_final' => $leaseDocument->is_final,
                'generated_at' => $leaseDocument->generated_at?->toISOString(),
                'file_item_id' => $leaseDocument->file_item_id,
            ],
        ]);
    }

    public function download(Request $request, Lease $lease, LeaseDocument $leaseDocument): BinaryFileResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertDocument($user, $workspace, $lease, $leaseDocument);
        abort_unless((new LeaseDocumentPolicy)->download($user, $leaseDocument, $workspace), 404);

        $fileItem = $leaseDocument->fileItem()->first();
        abort_if($fileItem === null, 404);

        $media = $fileItem->getFirstMedia('file');
        abort_if($media === null, 404);

        // The existing file-download convention (EntityFileController):
        // stream the media's bytes under its media file name — never a raw
        // storage path.
        return response()->download($media->getPath(), $media->file_name);
    }

    private function assertDocument(User $user, Workspace $workspace, Lease $lease, LeaseDocument $leaseDocument): void
    {
        // Nested-binding guard: the document must belong to the route lease
        // (a mismatched id is a 404, never a leak).
        abort_unless((int) $leaseDocument->lease_id === (int) $lease->id, 404);
        abort_unless((new LeaseDocumentPolicy)->view($user, $leaseDocument, $workspace), 404);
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
