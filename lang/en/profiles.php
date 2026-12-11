<?php

// Backend strings for the Profiles domain (Phase R1: workspace-scoped
// hardened profiles + encrypted identity registry). Frontend strings live
// in resources/js/i18n/{en,no}.ts.

return [
    'owner' => [
        'store_requires_owner_role' => 'The selected person must be a member of this workspace holding the Owner role.',
        'created' => 'Owner profile created.',
        'updated' => 'Owner profile updated.',
        'verified' => 'Owner profile verified and activated.',
        'suspended' => 'Owner profile suspended.',
        'deleted' => 'Owner profile deleted (archived).',
        'id_number_taken' => 'This document number is already registered to another profile in this workspace.',
        'id_number_invalid' => 'The document number contains no usable characters.',
    ],

    'client' => [
        'store_requires_client_role' => 'The selected person must be a member of this workspace holding the Client role.',
        'created' => 'Client profile created.',
        'updated' => 'Client profile updated.',
        'verified' => 'Client profile verified and activated.',
        'blocked' => 'Client profile blocked.',
        'deleted' => 'Client profile deleted (archived).',
        'id_number_taken' => 'This document number is already registered to another profile in this workspace.',
        'id_number_invalid' => 'The document number contains no usable characters.',
    ],
];
