<?php

declare(strict_types=1);

// Identity and profile hardening (Phase R1) — see
// app/Domains/Profiles/Services/IdentityVault.php for the sensitive-data
// key model.
return [
    'identity' => [
        // Dedicated encryption key for identity document numbers (base64,
        // hex, or any printable secret ≥32 characters). MUST be set in
        // production; dev/test derive purpose-separated keys from APP_KEY.
        'encryption_key' => env('IDENTITY_ENCRYPTION_KEY'),
        // Dedicated blind-index pepper for the id_hash HMAC (same rules).
        'blind_index_key' => env('IDENTITY_BLIND_INDEX_KEY'),
    ],
];
