<?php

declare(strict_types=1);

namespace App\Domains\Leases\Contracts;

/**
 * The PDF engine seam for the contract generator. The default
 * implementation posts the rendered contract HTML to the kit's Gotenberg
 * service (`/forms/chromium/convert/html`); tests bind a deterministic
 * fake. Keeping the engine behind an interface makes the SHA-256 integrity
 * chain testable without a running converter.
 */
interface ContractPdfEngine
{
    /**
     * Render the contract HTML to PDF bytes.
     */
    public function render(string $html, string $title): string;
}
