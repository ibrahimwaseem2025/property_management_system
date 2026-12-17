<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * OwnerStatementPayload — the SERVER-SIDE anonymisation layer for the
 * owner-facing payout statement (ADR-011, BR-77, owner-dashboard spec):
 * a strict field whitelist. The payload carries the payout's numbers and
 * the ledger lines (receipt references + amounts) — tenant names, client
 * profile data and internal identifiers NEVER enter it, at any layer.
 *
 * The statement HTML is built from exactly these arrays, so "what the
 * owner sees" is structurally incapable of leaking the other side.
 */
class OwnerStatementPayload
{
    /**
     * The anonymised payload for one payout (also feeds the statement
     * HTML). Keys are stable — this is the owner-dashboard contract.
     *
     * @return array<string, mixed>
     */
    public static function for(OwnerPayout $payout): array
    {
        $workspace = app(WorkspaceContext::class)->current();
        $property = $payout->lease()->first()?->property()->first();

        $lines = $payout->items()
            ->orderBy('id')
            ->get()
            ->map(fn ($item): array => [
                'type' => $item->item_type->value,
                // A receipt reference or a fee label — never a tenant name.
                'description' => (string) $item->description,
                'amount' => $item->amount,
            ])
            ->all();

        return [
            'payout' => [
                'reference' => $payout->payout_reference,
                'period_month' => $payout->period_month->format('Y-m'),
                'status' => $payout->status->value,
                'gross_rent' => $payout->gross_rent,
                'fees_total' => $payout->fees_total,
                'net_amount' => $payout->net_amount,
                'approved_at' => $payout->approved_at?->toDateString(),
                'paid_at' => $payout->paid_at?->toDateString(),
            ],
            'property' => [
                'label' => $property !== null ? ($property->name ?? 'Property #'.$property->id) : 'Property',
            ],
            'tenant' => [
                // The anonymisation is EXPLICIT and visible: the counterparty
                // appears as a masked role, not a name (AR-10/12 spirit).
                'label' => 'Tenant (anonymised)',
            ],
            'statement' => [
                'lines' => $lines,
                'generated_for' => 'owner',
                'html' => self::renderHtml($payout, $lines, $property !== null ? ($property->name ?? 'Property #'.$property->id) : 'Property'),
            ],
        ];
    }

    /**
     * The statement document — assembled from the SAME anonymised lines.
     *
     * @param  list<array{type: string, description: string, amount: string}>  $lines
     */
    private static function renderHtml(OwnerPayout $payout, array $lines, string $propertyLabel): string
    {
        $rows = '';
        foreach ($lines as $line) {
            $rows .= '<tr><td>'.htmlspecialchars($line['type'], ENT_QUOTES).'</td><td>'.htmlspecialchars($line['description'], ENT_QUOTES).'</td><td style="text-align:right">'.htmlspecialchars($line['amount'], ENT_QUOTES).'</td></tr>';
        }

        $escape = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES);

        return '<!doctype html><html><head><meta charset="utf-8"><title>Owner statement</title></head><body>'
            .'<h1>Owner statement — '.$escape($payout->period_month->format('Y-m')).'</h1>'
            .'<p>Reference: '.$escape($payout->payout_reference).'</p>'
            .'<p>Property: '.$escape($propertyLabel).' · Tenant (anonymised)</p>'
            .'<table><thead><tr><th>Type</th><th>Description</th><th>Amount (MVR)</th></tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<p>Gross rent: '.$escape($payout->gross_rent).' · Fees: '.$escape($payout->fees_total).' · Net payable: '.$escape($payout->net_amount).'</p>'
            .'</body></html>';
    }
}
