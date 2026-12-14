<?php

return [
    'modes' => ['light', 'dark', 'system'],

    // Inertia page names that are always light: signed-out and public screens, kiosks, the student
    // portal and anything that previews paper. Regex bodies that mean the same in PHP and JavaScript.
    'excluded' => [
        '^Auth/',
        '^StudentPortal/',
        'Print',
        '^Health/Statistics/', // opened to be printed
        'IdCard|DigitalId',
        'Kiosk',
        '^RequestCenter/Display$', // waiting-room screen with its own fixed colours
        'Public',
        'Verify',
        '^(Welcome|Developer)$',
    ],
];
