<?php

// Backend-strenger for Profiles-domenet (Phase R1: arbeidsområdeavgrensede
// herdede profiler + kryptert identitetsregister). Frontend-tekster ligger
// i resources/js/i18n/{en,no}.ts.

return [
    'owner' => [
        'store_requires_owner_role' => 'Den valgte personen må være medlem av dette arbeidsområdet med eierrollen.',
        'created' => 'Eierprofil opprettet.',
        'updated' => 'Eierprofil oppdatert.',
        'verified' => 'Eierprofilen er verifisert og aktivert.',
        'suspended' => 'Eierprofilen er suspendert.',
        'deleted' => 'Eierprofilen er slettet (arkivert).',
        'id_number_taken' => 'Dette dokumentnummeret er allerede registrert på en annen profil i dette arbeidsområdet.',
        'id_number_invalid' => 'Dokumentnummeret inneholder ingen brukbare tegn.',
    ],

    'client' => [
        'store_requires_client_role' => 'Den valgte personen må være medlem av dette arbeidsområdet med kunderollen.',
        'created' => 'Kundeprofil opprettet.',
        'updated' => 'Kundeprofil oppdatert.',
        'verified' => 'Kundeprofilen er verifisert og aktivert.',
        'blocked' => 'Kundeprofilen er blokkert.',
        'deleted' => 'Kundeprofilen er slettet (arkivert).',
        'id_number_taken' => 'Dette dokumentnummeret er allerede registrert på en annen profil i dette arbeidsområdet.',
        'id_number_invalid' => 'Dokumentnummeret inneholder ingen brukbare tegn.',
    ],
];
