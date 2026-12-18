<?php

// Backend strings for the Viewings domain (Phase R5: the ST-04 lifecycle,
// the BR-44 feedback minimum, the BR-42 escort window). Frontend strings
// live in resources/js/i18n/{en,no}.ts.

return [
    'lifecycle' => [
        'listing_not_bookable' => 'The offer :reference is not currently bookable (published and available).',
        'client_not_bookable' => 'Only an active client profile can book a viewing.',
        'time_not_future' => 'The viewing must be scheduled in the future.',
        'escort_collision' => 'The escort already has a viewing within the :window-minute meeting window.',
        'feedback_required' => 'A viewing cannot be completed without the client-interest outcome (the interested flag at minimum).',
        'reason_required' => 'A reason is required for this viewing action.',
    ],
];
