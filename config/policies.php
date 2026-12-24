<?php

// Policy documents people are asked to read, agree to, or choose on. Wording lives in the database
// (drafted from resources/policies/*.md); nothing is asked of anyone until a version is published.
return [
    'documents' => [
        'privacy_notice' => ['title' => 'Atlas Privacy Notice', 'action' => 'read', 'summary' => 'What Atlas collects, why, and your rights.'],
        'student_notice' => ['title' => 'Your information in Atlas', 'action' => 'read', 'summary' => 'Plain-language notice shown to students under 18.'],
        'terms_of_use' => ['title' => 'Atlas Terms of Use', 'action' => 'agree', 'summary' => 'The rules for using accounts, signatures and records.'],
        'optional_consents' => ['title' => 'Optional Consents', 'action' => 'choose', 'summary' => 'Yes or no choices such as publicity photos.'],
    ],

    // Age below which a student gets the student notice and is not asked the optional consents.
    'adult_age' => 18,

    // How long "Remind me later" silences the screen before the required date.
    'snooze_hours' => 24,

    // Routes the screen never blocks: signing out, two-step sign-in, the policies themselves,
    // and everything that raises or answers an emergency. EnforceHolidayBreak uses the same list.
    'exempt_routes' => [
        'logout', 'student-portal.logout', 'auth.google', 'auth.google.callback', 'health',
        'mfa.*', 'holiday.*', 'student-portal.holiday.*', 'policies.*', 'student-portal.policies.*', 'privacy.*',
        'sos.*', 'student-portal.sos.*', 'notices.*', 'impersonation.*',
        // Pictures attached to an emergency alert.
        'storage.proxy',
    ],
];
