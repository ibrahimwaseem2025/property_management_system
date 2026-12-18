<?php

// Backend-strenger for Acquisition-domenet (Phase R4: henvendelseskøen,
// matchmotoren og søknadsløpet). Frontend-tekster ligger i
// resources/js/i18n/{en,no}.ts.

return [
    'lifecycle' => [
        'unidentifiable' => 'En henvendelse krever enten en kundeprofil eller et kontaktnavn med telefonnummer eller e-post.',
        'branch_required' => 'Henvendelsen kan ikke rutes: ingen filial er tilgjengelig for dette arbeidsområdet.',
        'reason_required' => 'En begrunnelse er påkrevd for denne henvendelseshandlingen.',
    ],

    'application' => [
        'client_missing' => 'Kundeprofilen bak denne søknaden finnes ikke lenger.',
        'client_inactive' => 'Kundeprofilen er \':status\'; bare en aktiv kunde kan sende inn en søknad.',
        'listing_not_live' => 'Tilbudet :reference er for øyeblikket ikke publisert og tilgjengelig.',
        'start_date_invalid' => 'Den ønskalte startdatoen må være i dag eller senere.',
        'duration_out_of_bounds' => 'Den ønskalte varigheten må være mellom :min og :max måneder.',
        'offered_rent_positive' => 'Den tilbudte leien må være et positivt beløp.',
        'offered_rent_ceiling' => 'Den tilbudte leien overskrider det støttede beløpsområdet.',
        'open_cap_reached' => 'Denne kunden har allerede maksimalt :cap åpne søknader.',
        'open_application_exists' => 'Denne kunden har allerede en åpen søknad for denne enheten.',
        'reason_required' => 'En begrunnelse er påkrevd for denne søknadsbeslutningen.',
    ],
];
