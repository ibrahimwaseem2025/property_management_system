<?php

// Backend-strenger for Leases-domenet (Phase R6: ST-05-løpet,
// BR-52-godkjenningsporten, BR-54/55/56/58/59-reglene). Frontend-tekster
// ligger i resources/js/i18n/{en,no}.ts.

return [
    'lifecycle' => [
        'start_date_required' => 'Leiestartdatoen er påkrevd.',
        'duration_out_of_bounds' => 'Leieperioden må være mellom :min og :max måneder.',
        'live_lease_exists' => 'Denne enheten har allerede én aktiv leiekontrakt; en enhet kan kun ha én kontrakt som venter på signaturer, er delvis signert eller aktiv.',
        'term_overrides_only_on_draft' => 'Vilkåroverskrivelser gjelder bare første kontraktsversjon; bruk revisjonsflyten for endringer.',
        'reason_required' => 'En begrunnelse er påkrevd for denne leiehandlingen.',
    ],

    'party' => [
        'exactly_one_profile' => 'En kontraktspart må kobles til nøyaktig én profil — enten eiersiden eller kundesiden, aldri begge eller ingen.',
    ],
];
