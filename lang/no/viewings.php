<?php

// Backend-strenger for Viewings-domenet (Phase R5: ST-04-løpet,
// BR-44-tilbakemeldingsminimumet, BR-42-vinduet). Frontend-tekster ligger
// i resources/js/i18n/{en,no}.ts.

return [
    'lifecycle' => [
        'listing_not_bookable' => 'Tilbudet :reference er ikke mulig å booke nå (publisert og tilgjengelig).',
        'client_not_bookable' => 'Bare en aktiv kundeprofil kan booke en visning.',
        'time_not_future' => 'Visningen må planlegges i fremtiden.',
        'escort_collision' => 'Verten har allerede en visning innenfor :window-minutters vinduet.',
        'feedback_required' => 'En visning kan ikke fullføres uten kundeinteresse-resultatet (minst interessert-flagget).',
        'reason_required' => 'En begrunnelse er påkrevd for denne visningshandlingen.',
    ],

    // W2 HTTP-flaten (02-VIEWINGS-HTTP.md) — flashmeldinger ved endringer.
    'scheduled' => 'Visning planlagt.',
    'confirmed' => 'Visning bekreftet.',
    'rescheduled' => 'Visning flyttet.',
    'escort_assigned' => 'Vert tildelt.',
    'completed' => 'Visning fullført.',
    'feedback_recorded' => 'Tilbakemelding registrert.',
    'cancelled' => 'Visning avlyst.',
    'no_show_recorded' => 'Visning markert som ingen oppmøte.',

    // Meldinger for FormRequest-lukningsregler.
    'validation' => [
        'workspace_staff' => 'Den valgte medarbeideren er ikke en del av dette arbeidsområdet.',
    ],
];
