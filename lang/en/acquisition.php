<?php

// Backend strings for the Acquisition domain (Phase R4: the inquiry queue,
// the matchmaker and the application pipeline). Frontend strings live in
// resources/js/i18n/{en,no}.ts.

return [
    'lifecycle' => [
        'unidentifiable' => 'An inquiry needs either a client profile or a contact name with a phone number or email.',
        'branch_required' => 'The inquiry cannot be routed: no branch is available for this workspace.',
        'reason_required' => 'A reason is required for this inquiry action.',
    ],

    'inquiry' => [
        'created' => 'The inquiry has been logged.',
        'identified' => 'The inquiry has been linked to the client profile.',
        'assigned' => 'The inquiry has been assigned.',
        'progressed' => 'The inquiry is now in progress.',
        'closed' => 'The inquiry has been closed.',
    ],

    'matches' => [
        'queued' => 'The matchmaker run has been queued for this client.',
    ],

    'application' => [
        'client_missing' => 'The client profile behind this application no longer exists.',
        'client_inactive' => 'The client profile is \':status\'; only an active client can submit an application.',
        'listing_not_live' => 'The offer :reference is not currently published and available.',
        'start_date_invalid' => 'The requested start date must be today or later.',
        'duration_out_of_bounds' => 'The requested duration must be between :min and :max months.',
        'offered_rent_positive' => 'The offered rent must be a positive amount.',
        'offered_rent_ceiling' => 'The offered rent exceeds the supported amount range.',
        'open_cap_reached' => 'This client already holds the maximum of :cap open applications.',
        'open_application_exists' => 'This client already has an open application for this unit.',
        'reason_required' => 'A reason is required for this application decision.',
        'review_started' => 'The application review has started.',
        'information_requested' => 'Additional information has been requested from the applicant.',
        'review_resumed' => 'The application review has resumed.',
        'approved' => 'The application has been approved and the offer reserved.',
        'rejected' => 'The application has been rejected.',
        'withdrawn' => 'The application has been withdrawn.',
        'submitted' => 'Your application has been submitted.',
    ],
];
