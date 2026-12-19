<?php

/*
| Notification categories users can configure under Profile → Notifications.
| `mandatory` categories ignore the user's toggles and Do Not Disturb.
| `request_types` maps NotificationService::notifyUser() $requestType values to a
| category; anything unmapped falls under `default_category`.
*/
return [
    'default_category' => 'requests',

    'categories' => [
        'requests' => [
            'label' => 'Requests & approvals',
            'description' => 'Leave, IT, vehicle, facility, service and other request updates.',
            'mandatory' => false,
        ],
        'documents' => [
            'label' => 'Document tracking',
            'description' => 'Documents routed to you, returned, acknowledged or completed.',
            'mandatory' => false,
        ],
        'academic' => [
            'label' => 'Class records & academics',
            'description' => 'Class record, assessment tracker and compliance updates.',
            'mandatory' => false,
        ],
        'reminders' => [
            'label' => 'Reminders & digests',
            'description' => 'Scheduled reminders and summary emails.',
            'mandatory' => false,
        ],
        'digest' => [
            'label' => 'Digests',
            'description' => 'Daily to annual summary emails. Choose which ones under Email digests.',
            'mandatory' => false,
        ],
        'calendar' => [
            'label' => 'Calendar',
            'description' => 'Reminders for the events you add to My Calendar.',
            'mandatory' => false,
        ],
        'hazard' => [
            'label' => 'Hazard Pay',
            'description' => 'Your monthly hazard pay computation and feedback on it.',
            'mandatory' => false,
        ],
        'iheat' => [
            'label' => 'Hazard Exposure Assessment (iHEAT)',
            'description' => 'Updates on your iHEAT self-assessment, from submission to the committee’s final result.',
            'mandatory' => false,
        ],
        'announcements' => [
            'label' => 'Announcements',
            'description' => 'Campus-wide announcements and bulletins.',
            'mandatory' => false,
        ],
        'security' => [
            'label' => 'Security & account',
            'description' => 'Password, PIN and sign-in alerts. Always delivered.',
            'mandatory' => true,
        ],
        'emergency' => [
            'label' => 'Emergency (SOS)',
            'description' => 'Emergency alerts. Always delivered, even during Do Not Disturb.',
            'mandatory' => true,
        ],
    ],

    'request_types' => [
        'Signature Security' => 'security',
        'Document Tracking' => 'documents',
        'Class Record' => 'academic',
        'Weekly Assessment Tracker' => 'academic',
        'Summary of ILA Compliance' => 'academic',
        'Submission Rating Report' => 'academic',
        'Work Substitution Plan' => 'academic',
        'Research Requirement' => 'academic',
        'Improvement Plan' => 'academic',
        'Improvement Plan Reminder' => 'reminders',
        'Clinic Referral Reminder' => 'reminders',
        'Dorm Nightly Monitoring' => 'reminders',
        'IPCR Progress Reminder' => 'reminders',
        'Calendar Reminder' => 'calendar',
        'iHEAT' => 'iheat',
        'Hazard Pay Statement' => 'hazard',
        'Hazard Pay Feedback' => 'hazard',
    ],
];
