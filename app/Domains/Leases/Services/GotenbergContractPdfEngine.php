<?php

declare(strict_types=1);

namespace App\Domains\Leases\Services;

use App\Domains\Leases\Contracts\ContractPdfEngine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * GotenbergContractPdfEngine — the production PDF engine: posts the
 * contract HTML to the kit's Gotenberg service (docker-compose stack,
 * `GOTENBERG_URL`) and returns the rendered PDF bytes. The kit's file
 * pipeline already speaks Gotenberg for previews; the contract generation
 * reuses the same service rather than adding a new dependency (the
 * no-speculative-bloat rule).
 */
class GotenbergContractPdfEngine implements ContractPdfEngine
{
    public function render(string $html, string $title): string
    {
        $url = rtrim((string) config('files.gotenberg_url', 'http://gotenberg:3000'), '/').'/forms/chromium/convert/html';

        $response = Http::asMultipart()
            ->attach('files', $html, 'contract.html', ['Content-Type' => 'text/html'])
            ->attach('files', $title, 'title.txt', ['Content-Type' => 'text/plain'])
            ->timeout(60)
            ->post($url);

        if (! $response->successful()) {
            Log::error('Gotenberg contract render failed', ['status' => $response->status()]);

            throw new RuntimeException("The contract PDF service rejected the render request (HTTP {$response->status()}).");
        }

        return $response->body();
    }
}
