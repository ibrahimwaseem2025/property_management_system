<?php

declare(strict_types=1);

namespace App\Domains\Finance\Models;

use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * PaymentBuilder — the append-only ledger's query builder. A mass delete
 * bypasses the model's `deleting` event (Laravel fires no model events
 * for bulk statements), so the guard lives here: NO delete path exists on
 * the payments table through Eloquent (NFR-D01, BR-71).
 */
class PaymentBuilder extends Builder
{
    public function delete($id = null)
    {
        throw new RuntimeException('Payments are append-only (NFR-D01): rows are never deleted.');
    }

    public function forceDelete($id = null)
    {
        throw new RuntimeException('Payments are append-only (NFR-D01): rows are never deleted.');
    }
}
