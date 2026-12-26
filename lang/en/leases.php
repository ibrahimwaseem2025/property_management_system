<?php

// Backend strings for the Leases domain (Phase R6: the ST-05 lifecycle,
// the BR-52 approval gate, BR-54/55/56/58/59 rules). Frontend strings live
// in resources/js/i18n/{en,no}.ts.

return [
    'lifecycle' => [
        'start_date_required' => 'The lease start date is required.',
        'duration_out_of_bounds' => 'The lease term must be between :min and :max months.',
        'live_lease_exists' => 'This unit already has one live lease; a unit can hold only one lease awaiting signatures, partially signed or active.',
        'term_overrides_only_on_draft' => 'Term overrides only apply to the first contract generation; use the terms-revision flow for changes.',
        'reason_required' => 'A reason is required for this lease action.',
    ],

    'party' => [
        'exactly_one_profile' => 'A lease party must link exactly one profile — either the owner side or the client side, never both or neither.',
    ],

    // W3 HTTP surface mutation confirmations (03-LEASES-HTTP.md §C).
    'http' => [
        'drafted' => 'Lease drafted from the application.',
        'approved' => 'Lease approved.',
        'revised' => 'Lease terms revised; a new contract version was issued.',
        'sent_for_signatures' => 'The lease went out for signatures.',
        'contract_generated' => 'A new contract version was generated.',
        'activated' => 'The lease is now active.',
        'terminated' => 'The lease was terminated.',
        'cancelled' => 'The lease was cancelled.',
        'renewed' => 'A renewal lease was drafted.',
        'signed' => 'Signature recorded.',
        'declined' => 'Signature declined.',
    ],
];
