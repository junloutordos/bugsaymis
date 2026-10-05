<?php

/** Administration & platform. */
return [
    [
        'slug'     => 'users-and-roles',
        'title'    => 'Users, roles and permissions',
        'group'    => 'platform',
        'icon'     => 'KeyIcon',
        'summary'  => 'Maintain employee accounts, assign roles, and control what each role can open.',
        'keywords' => ['users', 'roles', 'permissions', 'assign role', 'administrator', 'account', 'access', 'employee account', 'inactive', 'badge id', 'salary grade'],
        'access'   => ['permissions' => ['users.view', 'roles.assign', 'hr.employees.manage']],
        'route'    => 'users.index',
        'audience' => ['Administrators', 'HR', 'MIS'],
        'overview' => [
            'Access in Atlas comes from roles. A role is a named set of permissions, and an account can hold several roles at once. A person sees a menu item or button only if one of their roles grants it. The Administrator role bypasses every permission check, so assign it sparingly.',
            'Users list the employee accounts with their division, office, category and salary grade. Inactive accounts are kept, not deleted.',
        ],
        'tasks' => [
            [
                'id'    => 'edit-user',
                'title' => 'Edit an employee account',
                'who'   => 'HR, Administrators',
                'steps' => [
                    'Open All Users, filter by division or category, or search by name, email, employee number or biometric ID.',
                    'Choose Edit on the person. Update details such as position, division, office, employment category, salary grade and step, employee number, and emergency contact.',
                    'Pick the division first; the office list then shows only that division’s offices.',
                    'Change Account Status to make an account inactive. Save.',
                ],
                'tip' => 'The employee number is printed on the CR-80 ID card and follows the format E13-YYYY-MM-XXX.',
            ],
            [
                'id'    => 'assign-roles',
                'title' => 'Assign or remove roles',
                'who'   => 'Administrators',
                'steps' => [
                    'Open Assign Roles, select the user, and add or remove roles. People can hold more than one.',
                    'The person sees the change the next time their page loads.',
                ],
            ],
            [
                'id'    => 'manage-roles',
                'title' => 'Create a role or change what it can do',
                'who'   => 'Administrators',
                'steps' => [
                    'Open User Roles and choose New Role to create one, or edit an existing role’s name.',
                    'Open Roles & Permissions to choose which permissions each role holds. Permissions are named in the form module.area.action, for example hr.leave.approve.',
                ],
                'tip' => 'Change a role’s permissions with care: the change applies to everyone holding that role.',
            ],
        ],
        'problems' => [
            ['q' => 'Someone cannot see a module.', 'a' => 'Check their roles under Assign Roles, then check that one of those roles holds the module’s permission under Roles & Permissions.'],
            ['q' => 'Why is an account inactive instead of deleted?', 'a' => 'Their leave, payroll, requests and approvals reference the account. Inactive keeps that history while stopping sign-in.'],
        ],
        'related' => ['org-structure', 'employee-records'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'org-structure',
        'title'    => 'Divisions, offices and campus setup',
        'group'    => 'platform',
        'icon'     => 'BuildingOffice2Icon',
        'summary'  => 'Set up divisions and their chiefs, offices and units, buildings, rooms, vehicles and facilities.',
        'keywords' => ['division', 'office', 'unit', 'chief', 'org structure', 'campus', 'building', 'room', 'vehicle', 'facility', 'acronym', 'signature'],
        'access'   => ['permissions' => ['roles.assign', 'org.view', 'vehicles.manage', 'facilities.manage']],
        'route'    => 'roles.divisions',
        'audience' => ['Administrators', 'HR'],
        'overview' => [
            'The organization setup drives approvals, because requests route to the Division Chief of the requester’s division, and it feeds reports, schedules and printed signatories. Keep it accurate.',
        ],
        'tasks' => [
            [
                'id'    => 'divisions',
                'title' => 'Manage divisions',
                'who'   => 'Administrators',
                'steps' => [
                    'Open Division and choose New Division.',
                    'Enter the name, optional acronym, the Division Chief and the year assigned, and set the status to Active or Not Active.',
                    'Use Upload signature to attach the chief’s electronic signature image (PNG, JPG or SVG) where printed forms need it.',
                ],
                'tip' => 'Changing the Division Chief changes who receives that division’s approvals from then on.',
            ],
            [
                'id'    => 'offices',
                'title' => 'Manage offices and units',
                'who'   => 'Administrators',
                'steps' => [
                    'Open Office/Unit and choose + New Office. Pick the division and, optionally, the unit head.',
                    'Each office has a client satisfaction survey QR code. Use QR Survey on its row to copy the public link or download a printable PDF.',
                    'Org Structure shows the whole tree of units, with versions, reports and a PDF. If divisions or offices are not yet linked to org units, use Sync Data to rebuild the tree from them.',
                ],
            ],
            [
                'id'    => 'places',
                'title' => 'Manage buildings, rooms, vehicles and facilities',
                'who'   => 'Administrators',
                'steps' => [
                    'Use Campus, Buildings and Rooms to maintain places that other modules, such as room schedules and equipment, refer to.',
                    'Use Vehicle and Facility to maintain what staff can request under General Services.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A request went to the wrong approver.', 'a' => 'Check the requester’s division, that division’s chief, and the division’s status. Approvals follow those records.'],
        ],
        'related' => ['users-and-roles', 'vehicle-requests'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'announcements',
        'title'    => 'Announcements',
        'group'    => 'platform',
        'icon'     => 'MegaphoneIcon',
        'summary'  => 'Publish campus-wide or targeted announcements with a poster, and read the ones addressed to you.',
        'keywords' => ['announcement', 'advisory', 'poster', 'audience', 'publish', 'draft', 'recipients', 'notice', 'acknowledge'],
        'access'   => [],
        'route'    => 'announcements.index',
        'audience' => ['Everyone (read)', 'Campus Director and announcement managers (publish)'],
        'overview' => [
            'Everyone can open Announcements to read the ones addressed to them. People with the announcements permission can also write and publish them. Publishing sends each recipient a notification, and some notices must be acknowledged before the person continues.',
        ],
        'tasks' => [
            [
                'id'    => 'publish-announcement',
                'title' => 'Publish an announcement',
                'who'   => 'Announcement managers',
                'steps' => [
                    'Choose New Announcement.',
                    'Enter the title and details. Add a poster or art card if you have one (JPEG, PNG or WebP, up to 5 MB).',
                    'Choose the audience and, if you need a specific list, search and add the recipients by name.',
                    'Save it as a Draft to review later, or choose Publish. Use the status filter to find Published and Draft items.',
                ],
                'tip' => 'Check the audience before publishing. A published announcement notifies recipients immediately.',
            ],
            [
                'id'    => 'read-announcements',
                'title' => 'Read announcements',
                'steps' => [
                    'Open Announcements under Administration, or use the notification that links to one.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I published by mistake.', 'a' => 'Contact an administrator right away. Recipients may already have been notified, so follow up with a correction announcement.'],
        ],
        'related' => ['notifications', 'sos-emergency'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'issuances',
        'title'    => 'Official issuances and OED repository',
        'group'    => 'platform',
        'icon'     => 'DocumentTextIcon',
        'summary'  => 'Draft, sign and release control-numbered memoranda and orders, and search the OED document repository.',
        'keywords' => ['issuance', 'memo', 'memorandum', 'order', 'control number', 'sign and release', 'acknowledge', 'archive', 'scan', 'oed', 'knowledge management', 'repository', 'reference no'],
        'access'   => ['permissions' => ['issuances.manage', 'issuances.view', 'km.view']],
        'route'    => 'issuances.index',
        'audience' => ['Campus Director', 'Records staff', 'Recipients'],
        'overview' => [
            'An issuance is an official campus document with a control number, such as a memorandum or order. It is typed in Atlas or uploaded as a scan, signed with the issuer’s PIN, and released to chosen recipients, who receive it by email and in Atlas and can acknowledge receipt. Every released issuance carries a QR code and a content hash so alterations are detected.',
            'The OED issuance repository is a separate searchable library of official documents. Its search covers the text of scanned PDFs as well as titles.',
        ],
        'tasks' => [
            [
                'id'    => 'create-issuance',
                'title' => 'Create and release an issuance',
                'who'   => 'Records staff, Campus Director',
                'steps' => [
                    'Open Issuances and choose New Issuance.',
                    'Pick the issuance type, then enter the title or subject.',
                    'Write the content in the editor, or upload a scan (PDF, JPG or PNG, up to 20 MB). Type only the body in the editor; the letterhead and signature are added for you.',
                    'Choose the recipients, then Sign & Release and confirm with your PIN. Release is permanent.',
                ],
                'tip' => 'Select at least one recipient before releasing. The release button warns you if none is selected.',
            ],
            [
                'id'    => 'manage-issuance',
                'title' => 'Follow up on an issuance',
                'who'   => 'Records staff',
                'steps' => [
                    'Open the issuance to see who has acknowledged it, and use Resend email or Resend All for delivery failures.',
                    'Use Add Recipient to extend the distribution list afterwards.',
                    'Add Related Document to attach an addendum, erratum, corrigendum or appendix. Archive removes it from the active list; Restore brings it back.',
                ],
            ],
            [
                'id'    => 'acknowledge',
                'title' => 'Acknowledge receipt',
                'who'   => 'Recipients',
                'steps' => [
                    'Open the issuance from your email or notification and choose Acknowledge Receipt.',
                ],
            ],
            [
                'id'    => 'oed-repository',
                'title' => 'Search the OED repository',
                'steps' => [
                    'Open OED Issuances and search by title, reference number or description. Filter by category or year.',
                    'Managers can Upload Document and use Manage Categories. A category’s code is permanent once created.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A recipient did not get the email.', 'a' => 'Open the issuance and look at the delivery status per recipient. Use Resend email after fixing the address.'],
        ],
        'related' => ['printing-and-verification', 'document-tracking'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'certificate-of-appearance',
        'title'    => 'Certificate of appearance',
        'group'    => 'platform',
        'icon'     => 'DocumentCheckIcon',
        'summary'  => 'Request or issue certificates of appearance for outside visitors, each with its own control number and QR code.',
        'keywords' => ['certificate of appearance', 'coa', 'visitor', 'guest', 'external', 'request', 'ocd', 'issue', 'resend'],
        'access'   => ['permissions' => ['coa.manage', 'coa.request']],
        'route'    => 'coa.requests.index',
        'audience' => ['Employees (request)', 'Campus Director (approve)', 'Records (issue directly)'],
        'overview' => [
            'A certificate of appearance confirms that an outside visitor appeared at the campus on a stated date for a stated purpose. Each visitor gets their own certificate with a control number in the form COA-2026-0001 and a QR code. Certificates are emailed to the visitors.',
            'Any employee can request certificates for their own visitors. The Campus Director approves and signs. Records and the Campus Director can also encode a visit and issue certificates directly.',
        ],
        'flow' => ['You request', 'Campus Director approves with PIN', 'Certificates issued', 'Visitors and you are emailed'],
        'tasks' => [
            [
                'id'    => 'request-coa',
                'title' => 'Request certificates for your visitors',
                'who'   => 'Employees',
                'steps' => [
                    'Open Administration, then My COA Requests, and choose New Request.',
                    'Enter the purpose, the office or unit visited, and the date or date range of the visit.',
                    'Add each visitor with full name, email, organization and position. Each visitor receives their own certificate.',
                    'Submit. The request shows as Pending OCD until the Campus Director decides.',
                ],
                'tip' => 'Check the visitors’ email addresses before you submit. You cannot edit a request, so if you spot a mistake, cancel it and file a new one.',
            ],
            [
                'id'    => 'track-coa',
                'title' => 'Track and download',
                'who'   => 'Employees',
                'steps' => [
                    'Open My COA Requests. The status is Pending OCD, Issued, Declined or Cancelled. A declined request shows the reason.',
                    'When issued, open the request and use the download icon beside each visitor. You also receive an email with all the certificates attached.',
                    'Choose Cancel while a request is still pending to withdraw it.',
                ],
            ],
            [
                'id'    => 'approve-coa',
                'title' => 'Approve or decline a request',
                'who'   => 'Campus Director',
                'steps' => [
                    'Open Approvals and the Certificates of Appearance tab.',
                    'Review the purpose, dates and visitors. Choose Approve and enter your PIN, or Decline and write the reason.',
                    'On approval Atlas assigns control numbers, signs every certificate, creates the PDFs and emails the visitors and the requester.',
                ],
            ],
            [
                'id'    => 'issue-coa',
                'title' => 'Encode and issue a visit directly',
                'who'   => 'Records, Campus Director',
                'steps' => [
                    'Open Certificate of Appearance and choose New Visit. Enter the visit and the visitors and save it as a draft; a draft can be edited or deleted.',
                    'Choose Issue and enter your PIN. Control numbers are assigned and the certificates are emailed.',
                    'If an email bounced, open the visit and choose Resend on that certificate.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A visitor did not receive the certificate.', 'a' => 'The visitor’s email may be wrong or the message went to spam. Records can resend it from the visit. As the requester you also have the PDFs and can forward them.'],
            ['q' => 'How does someone check a certificate is real?', 'a' => 'They scan the QR code on it, which opens a public page that confirms the details. Altered certificates fail the check.'],
        ],
        'related' => ['approvals-inbox', 'printing-and-verification'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'executive-dashboard',
        'title'    => 'ManCom deck',
        'group'    => 'platform',
        'icon'     => 'PresentationChartLineIcon',
        'summary'  => 'A campus-wide scorecard for the Campus Director and division chiefs, with items that need attention.',
        'keywords' => ['executive', 'mancom', 'scorecard', 'attention', 'division', 'analytics', 'deck'],
        'access'   => ['permissions' => ['executive.dashboard.view']],
        'route'    => 'executive.dashboard',
        'audience' => ['Campus Director', 'Division chiefs'],
        'overview' => [
            'The ManCom deck summarizes the platform for management. A list of items needing attention sits at the top, and a division scorecard sits below. A scope selector switches between campus-wide figures and a single division. You can refresh the data or print the page.',
        ],
        'tasks' => [
            [
                'id'    => 'use-deck',
                'title' => 'Read the deck',
                'steps' => [
                    'Open ManCom Deck and choose the scope, either All divisions (campus-wide) or one division.',
                    'Work through any attention items first. If none apply, the page says all clear.',
                    'Click a column heading in the scorecard to sort divisions by it. Choose Refresh for current figures and Print for a copy.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['approvals-inbox'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'sos-emergency',
        'title'    => 'SOS emergency',
        'group'    => 'platform',
        'icon'     => 'ShieldExclamationIcon',
        'summary'  => 'Raise an emergency alert from any screen, and respond to alerts from the command center.',
        'keywords' => ['sos', 'emergency', 'alert', 'panic', 'drrm', 'security', 'silent', 'command center', 'responder', 'false alarm'],
        'access'   => [],
        'route'    => 'sos.index',
        'audience' => ['Everyone (raise an alert)', 'DRRM coordinators and security (respond)'],
        'overview' => [
            'Every signed-in employee, and students in the Student Portal, can raise an SOS. It is never blocked by permissions. The alert reaches the responders on duty live and by SMS, email and push, and escalates if nobody responds in time.',
            'Because a real alert triggers real responses, Atlas asks you to choose a category, hold to confirm, and gives a short countdown during which you can cancel. Repeated false alarms are reported to an administrator.',
        ],
        'tasks' => [
            [
                'id'    => 'raise-sos',
                'title' => 'Raise an alert',
                'steps' => [
                    'Press the SOS badge at the edge of the screen.',
                    'Choose the category that matches what is happening.',
                    'Hold to confirm. A short countdown follows, and you can cancel it if you pressed by mistake.',
                    'After sending, a status window shows who has been notified and who is responding.',
                ],
                'tip' => 'If you are in danger and cannot show a visible alert, a long-press triggers a silent alert with no on-screen indication.',
            ],
            [
                'id'    => 'respond-sos',
                'title' => 'Respond to an alert',
                'who'   => 'Responders',
                'steps' => [
                    'When an alert arrives, a responder window opens on your screen. Open SOS Emergency, then Command Center.',
                    'Claim the alert so others know you are responding, and use the reporter’s location and live status to find them.',
                    'Choose Resolve when the incident is handled. Closed alerts appear under History, with statistics under Stats.',
                ],
            ],
            [
                'id'    => 'sos-settings',
                'title' => 'Configure SOS',
                'who'   => 'Administrators',
                'steps' => [
                    'Open SOS Emergency, then Settings.',
                    'Escalation Tiers set who is notified, in order, and the timeout in minutes before the alert escalates to the next tier. Leave the timeout blank on the final tier. A tier can notify external contacts.',
                    'External Contacts holds outside numbers or emails, and Responder Mobile Numbers holds the mobile numbers used for SMS.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I pressed SOS by accident.', 'a' => 'Cancel during the countdown. If the alert already went out, tell the responders directly so they stand down.'],
        ],
        'related' => ['announcements', 'notifications'],
        'updated' => '2026-10-05',
    ],
];
