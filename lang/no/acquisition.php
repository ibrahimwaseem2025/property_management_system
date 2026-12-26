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

    'inquiry' => [
        'created' => 'Henvendelsen er registrert.',
        'identified' => 'Henvendelsen er knyttet til kundeprofilen.',
        'assigned' => 'Henvendelsen er tildelt.',
        'progressed' => 'Henvendelsen er nå under behandling.',
        'closed' => 'Henvendelsen er lukket.',
    ],

    'matches' => [
        'queued' => 'En matchmotor-kjøring er lagt i kø for denne kunden.',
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
        'review_started' => 'Behandlingen av søknaden er startet.',
        'information_requested' => 'Det er bedt om tilleggsopplysninger fra søkeren.',
        'review_resumed' => 'Behandlingen av søknaden er gjenopptatt.',
        'approved' => 'Søknaden er godkjent og tilbudet reservert.',
        'rejected' => 'Søknaden er avslått.',
        'withdrawn' => 'Søknaden er trukket tilbake.',
        'submitted' => 'Søknaden din er sendt inn.',
    ],
];
