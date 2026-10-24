<?php

/** Getting started — shared by every account. */
return [
    [
        'slug'     => 'signing-in',
        'title'    => 'Signing in and finding your way',
        'group'    => 'start',
        'icon'     => 'ArrowRightOnRectangleIcon',
        'summary'  => 'Sign in with your PSHS-CRC Google account, set up your signature PIN, and learn what the sidebar and top bar do.',
        'keywords' => ['login', 'log in', 'google', 'account', 'password', 'sidebar', 'menu', 'dashboard', 'cannot sign in', 'access denied'],
        'access'   => [],
        'audience' => ['Everyone'],
        'overview' => [
            'Atlas signs you in with your official PSHS-CRC Google account (@crc.pshs.edu.ph). There is no separate Atlas password. Personal Gmail addresses are rejected, and a signed-in session that does not use a school address is ended automatically.',
            'The sidebar only lists modules your roles and permissions allow, so two colleagues can see different menus. If a module in this Help Center is missing from your sidebar, it is not assigned to your account.',
        ],
        'tasks' => [
            [
                'id'    => 'sign-in',
                'title' => 'Sign in',
                'steps' => [
                    'Open Atlas and choose Continue with Google.',
                    'Pick your @crc.pshs.edu.ph account. If your browser offers a personal account, choose “Use another account” instead.',
                    'You land on your dashboard: your pending items, announcements and shortcuts.',
                ],
                'tip' => 'If the Google account is correct but Atlas still refuses it, your employee record may not exist yet or may have a different email. Ask HR to check; MIS can correct the address.',
            ],
            [
                'id'    => 'set-up-signature',
                'title' => 'Set up your digital signature and PIN',
                'steps' => [
                    'Open your profile menu at the top right and choose Digital Signature.',
                    'Draw your signature in the box with your mouse or finger, or upload a PNG of it (a transparent background works best).',
                    'Set a 6-digit PIN and confirm it. Atlas asks for this PIN whenever you approve, sign or issue a document, and records the signature against your name.',
                ],
                'tip' => 'Approvers cannot sign until a signature is on file. Set it up before your first approval, not when one is waiting. Details are in Profile and digital signature.',
            ],
            [
                'id'    => 'top-bar',
                'title' => 'What the top bar does',
                'steps' => [
                    'The bell shows alerts for things that need you: approvals waiting, announcements and status changes on your requests.',
                    'The chat icon opens messaging with colleagues.',
                    'Help opens this Help Center, the data privacy policy and the QMS manuals.',
                    'Your profile menu holds your photo, signature and PIN, and sign-out.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I signed in but a module I need is not in the sidebar.', 'a' => 'Access is granted by role. Ask HR or MIS to review the roles on your account. Administrators cannot see your menu from theirs, so tell them the module name.'],
            ['q' => 'Atlas signed me out right after I signed in.', 'a' => 'You most likely used a non-school Google account. Sign out of Google in that browser or use another account, and sign in again with your @crc.pshs.edu.ph address.'],
        ],
        'related' => ['profile-and-signature', 'approvals-inbox', 'reporting-a-problem'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'approvals-inbox',
        'title'    => 'Approvals inbox',
        'group'    => 'start',
        'icon'     => 'InboxIcon',
        'summary'  => 'One queue for everything waiting on your approval or signature, across leave, requests, schedules and documents.',
        'keywords' => ['approve', 'approval', 'sign', 'pin', 'decline', 'pending', 'inbox', 'forwarded'],
        'access'   => ['roles' => ['Administrator', 'DivisionChief', 'OCD', 'GSU Head', 'FAD Chief', 'HR', 'AUH', 'ClassRecordApprover']],
        'route'    => 'approvals.inbox',
        'audience' => ['Division chiefs', 'Campus Director', 'GSU and FAD heads', 'HR', 'Academic unit heads'],
        'overview' => [
            'Requests that need a decision from you appear here as tabs, one per type: IT job requests, vehicle, facility, work and service requests, messengerial requests, gate passes, leave, IPCR schedules, class schedules, computer-lab schedules, assessment deletions, class record quarters for check, class record unlock requests, HR document requests and employee-filed Certificates of Appearance. Each tab only lists items waiting at your stage.',
            'Approving is a signed act. When you approve, Atlas asks for your signing PIN and records your signature on the request. Declining asks for a reason, which the requester sees.',
        ],
        'tasks' => [
            [
                'id'    => 'review-and-approve',
                'title' => 'Review and approve an item',
                'who'   => 'Approvers',
                'steps' => [
                    'Open Approvals from the sidebar and pick the tab you want.',
                    'Open an item to read its details. The panel shows what the requester entered and the earlier stages’ remarks.',
                    'Choose Approve and enter your signing PIN, or choose Decline and write the reason.',
                    'The item leaves your queue. The requester and the next approver are notified.',
                ],
                'tip' => 'If the PIN is wrong the dialog stays open with an error and nothing is changed, so you can retype it.',
            ],
            [
                'id'    => 'print-queue',
                'title' => 'Print your pending list',
                'who'   => 'Approvers',
                'steps' => [
                    'Use Print all to print every tab, or Print on one tab to print only that tab.',
                    'The print layout uses the same scoping as your inbox, so it never includes items that are not yours.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A request I expected is not in my inbox.', 'a' => 'The inbox only shows items waiting at your stage. If it is still with an earlier approver, it appears here when it reaches you. Division chiefs see their own division’s items only.'],
            ['q' => 'It says I need to upload my signature.', 'a' => 'Approving needs a signature on file. Add one in your profile, then retry.'],
            ['q' => 'Two people approved the same item.', 'a' => 'The second attempt is refused with a message that the item was already acted on. The first decision stands.'],
        ],
        'related' => ['signing-in', 'leave-applications', 'class-records'],
        'routes'  => ['approvals.inbox'],
        'page_tasks' => ['approvals.inbox' => 'review-and-approve'],
        'tours' => [
            [
                'id'      => 'approvals-inbox',
                'title'   => 'Tour: the approvals inbox',
                'summary' => 'Where everything waiting on your approval or signature lives.',
                'routes'  => ['approvals.inbox'],
                'steps'   => [
                    ['target' => null, 'title' => 'Everything waiting on you', 'body' => 'This one inbox gathers every request that needs your approval or signature, grouped by type. It only lists items waiting at your own stage.'],
                    ['target' => 'approvals-tabs', 'title' => 'Tabs by request type', 'body' => 'Each tab is one request type, such as leave, gate passes or class record quarters. The number on a tab is how many items wait at your stage.'],
                    ['target' => 'approvals-search', 'title' => 'Search the open tab', 'body' => 'Filter the current tab by requestor, reference number or summary to find one item quickly.'],
                    ['target' => 'approvals-table', 'title' => 'Review and decide', 'body' => 'Each row is a pending item. Choose Review to read its details, then Approve with your signing PIN or Decline with a reason. The item then leaves your queue.'],
                    ['target' => 'approvals-print', 'title' => 'Print your pending list', 'body' => 'Print all prints every tab; the per-tab Print button prints only the tab you are viewing. Both use the same scoping as your inbox.'],
                ],
            ],
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'reporting-a-problem',
        'title'    => 'Reporting a problem',
        'group'    => 'start',
        'icon'     => 'ExclamationTriangleIcon',
        'summary'  => 'Send MIS an error report with a screenshot and a reference number you can quote.',
        'keywords' => ['error', 'bug', 'broken', 'report', 'screenshot', 'ERR', 'not working', 'support'],
        'access'   => [],
        'route'    => 'error-reports.my',
        'audience' => ['Everyone'],
        'overview' => [
            'When something fails or looks wrong, file an error report instead of describing it by message. Atlas attaches a screenshot of the page and gives the report a number in the form ERR-2026-0001, which MIS uses to find it.',
        ],
        'tasks' => [
            [
                'id'    => 'file-report',
                'title' => 'File an error report',
                'steps' => [
                    'Stay on the page where the problem happened and open Help, then choose the error report option.',
                    'Describe what you were trying to do and what happened instead.',
                    'Submit. Note the ERR reference number shown after sending.',
                ],
            ],
            [
                'id'    => 'track-report',
                'title' => 'Follow up on a report',
                'steps' => [
                    'Open My Error Reports under MIS to see the status of each report you filed.',
                    'Quote the ERR number if you contact MIS directly.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'The error report button does not open.', 'a' => 'Reload the page and try once more. If it still fails, message MIS in Chat with the page address and what you were doing.'],
        ],
        'related' => ['signing-in'],
        'routes'  => ['error-reports.my'],
        'page_tasks' => ['error-reports.my' => 'track-report'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'profile-and-signature',
        'title'    => 'Profile and digital signature',
        'group'    => 'start',
        'icon'     => 'UserIcon',
        'summary'  => 'Update how your name appears, change your photo, set your signing PIN, and open your digital ID.',
        'keywords' => ['profile', 'photo', 'signature', 'pin', 'digital id', 'qr', 'name', 'nickname', 'title', 'ph.d', 'reset pin'],
        'access'   => [],
        'route'    => 'profile.edit',
        'audience' => ['Everyone'],
        'overview' => [
            'Your profile has two kinds of fields. You control your photo, nickname, pre- and post-nominal titles and specialization. HR or an administrator controls your email, employee number, employment category, position, division, office, salary grade and account status, so those are shown but cannot be changed here.',
            'Pre-nominal titles (for example Dr. or Engr.) and post-nominal titles (for example Ph.D. or LPT) appear before and after your name on signed documents. Leave them blank if you do not use them.',
        ],
        'tasks' => [
            [
                'id'    => 'update-profile',
                'title' => 'Update your profile',
                'steps' => [
                    'Open your profile menu and choose Edit Profile, or open My Profile.',
                    'Change the photo (JPEG or PNG, up to 5 MB), nickname, titles or specialization. The nickname is used in your dashboard greeting.',
                    'Save. The photo shows “New photo selected — save to apply” until you do.',
                ],
            ],
            [
                'id'    => 'set-pin',
                'title' => 'Set or change your signing PIN',
                'steps' => [
                    'Open Digital Signature from your profile.',
                    'If you already have a signature image, just set the 6-digit PIN. You do not need to upload the signature again.',
                    'Enter the PIN twice, using Show PIN if you want to check it, and save.',
                ],
                'tip' => 'Never share your PIN. Anything signed with it is recorded as signed by you. If you forget it, ask MIS to reset it.',
            ],
            [
                'id'    => 'digital-id',
                'title' => 'Open your digital ID',
                'steps' => [
                    'Choose Employee Digital ID from your profile.',
                    'Tap the card to flip it. The front shows your photo and QR code; the back shows your ID and emergency-contact details.',
                    'Anyone scanning the QR sees whether you are currently active, without signing in. The QR does not contain personal data.',
                    'Choose Print ID Card to print it. In the print dialog set Scale to Actual size / 100%, not Fit to page.',
                ],
                'tip' => 'If your ID is lost, ask HR to revoke and reissue it. Revoking makes every printed copy fail verification.',
            ],
        ],
        'problems' => [
            ['q' => 'I cannot change my email or position.', 'a' => 'Those fields are managed by HR. Ask HR to update your record and the change shows here.'],
            ['q' => 'My name shows without my title on a signed document.', 'a' => 'Add your pre- or post-nominal title in your profile. Documents signed afterwards use it; documents already signed keep the name they were signed with.'],
        ],
        'related' => ['signing-in', 'approvals-inbox'],
        'routes'  => ['profile.edit', 'profile.digital-id', 'profile.signature'],
        'page_tasks' => ['profile.digital-id' => 'digital-id'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'personal-dashboard',
        'title'    => 'Your dashboard',
        'group'    => 'start',
        'icon'     => 'HomeIcon',
        'summary'  => 'The page you land on after signing in: what needs you, your schedule, and announcements.',
        'keywords' => ['dashboard', 'home', 'landing', 'widgets', 'pending', 'shortcuts', 'announcements'],
        'access'   => [],
        'route'    => 'dashboard',
        'audience' => ['Everyone'],
        'overview' => [
            'Your dashboard shows what is relevant to your role: your own pending requests, items waiting for your action, upcoming schedule items and announcements addressed to you. What you see differs by role. Approvers see counts of pending approvals, HR sees attendance summaries, and faculty see their teaching load.',
            'The dashboard only summarizes. Each card links to the module where you act on it.',
        ],
        'tasks' => [
            [
                'id'    => 'use-dashboard',
                'title' => 'Use your dashboard',
                'steps' => [
                    'Look at the cards that need action first, such as approvals waiting on you or requests returned to you.',
                    'Click a card or row to open the matching module.',
                    'Read new announcements. Some require you to acknowledge them before you can continue.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A card I expect is missing.', 'a' => 'Dashboard content follows your roles and teaching load, not just your job title. Ask HR or MIS if you think a role is missing from your account.'],
        ],
        'related' => ['approvals-inbox', 'notifications'],
        'route'   => 'dashboard',
        'routes'  => ['dashboard'],
        'page_tasks' => ['dashboard' => 'use-dashboard'],
        'tours' => [
            [
                'id'      => 'personal-dashboard',
                'title'   => 'Tour: your dashboard',
                'summary' => 'The cards on your landing page and what each one is for.',
                'routes'  => ['dashboard'],
                'steps'   => [
                    ['target' => null, 'title' => 'Your landing page', 'body' => 'This is where you land after signing in. It summarizes what needs you and links out to the module where you act on it.'],
                    ['target' => 'dashboard-hero', 'title' => 'Greeting and quick links', 'body' => 'Your photo, name and role sit here, with shortcut buttons to the pages you open most.'],
                    ['target' => 'dashboard-needs-action', 'title' => 'Needs Action', 'body' => 'Approvals waiting on you, routed documents, acknowledgments and activity evaluations gather here. Click a row to open it.'],
                    ['target' => 'dashboard-requests', 'title' => 'My Requests', 'body' => 'The requests you filed, with their current status, so you can follow where each one stands.'],
                    ['target' => 'dashboard-calendar', 'title' => 'My Calendar', 'body' => 'Your upcoming leave, travel, activities and other dated items, with the next few listed below the month view.'],
                    ['target' => 'dashboard-notifications', 'title' => 'Notifications', 'body' => 'Recent alerts for your requests and approvals. The bell at the top of every page shows the same list.'],
                ],
            ],
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'notifications',
        'title'    => 'Notifications',
        'group'    => 'start',
        'icon'     => 'BellIcon',
        'summary'  => 'The bell, browser push alerts, and what triggers them.',
        'keywords' => ['notification', 'bell', 'push', 'alert', 'mark all read', 'browser', 'permission'],
        'access'   => [],
        'audience' => ['Everyone'],
        'overview' => [
            'The bell at the top of Atlas lists alerts for things that need you: approvals waiting, a request moving to the next stage or being declined, announcements and emergency notices. Each alert links to the item.',
            'If you allow browser notifications, Atlas also sends a push alert when Atlas is not the active tab.',
        ],
        'tasks' => [
            [
                'id'    => 'read-notifications',
                'title' => 'Read and clear notifications',
                'steps' => [
                    'Click the bell to open the list, then click an item to open it.',
                    'Choose Mark all read to clear the counter.',
                ],
            ],
            [
                'id'    => 'enable-push',
                'title' => 'Turn on browser alerts',
                'steps' => [
                    'When your browser asks whether Atlas may show notifications, choose Allow.',
                    'If you chose Block earlier, change it in the browser’s site settings for Atlas and reload the page.',
                ],
                'tip' => 'Push alerts depend on the browser and device. If you do not get them, the bell still has everything.',
            ],
        ],
        'problems' => [
            ['q' => 'I get no push alerts.', 'a' => 'The browser may have notifications blocked for Atlas, or the browser does not support them. The bell works either way.'],
        ],
        'related' => ['approvals-inbox', 'announcements'],
        'route'   => 'notifications.index',
        'routes'  => ['notifications.index'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'printing-and-verification',
        'title'    => 'Printing documents and verifying QR codes',
        'group'    => 'start',
        'icon'     => 'QrCodeIcon',
        'summary'  => 'How Atlas PDFs, printouts and QR verification work, and how to check that a document is genuine.',
        'keywords' => ['pdf', 'print', 'qr', 'verify', 'authentic', 'genuine', 'control number', 'tampered', 'download'],
        'access'   => [],
        'audience' => ['Everyone'],
        'overview' => [
            'Official outputs such as leave forms, certificates, issuances, IDs and gate passes are produced as PDFs or print pages. Many carry a control number and a QR code. Scanning the QR opens a public page that shows whether the document is authentic and its key details. No sign-in is needed.',
            'A document that has been altered after it was signed fails verification and the page says so.',
        ],
        'tasks' => [
            [
                'id'    => 'print-document',
                'title' => 'Print or save a document',
                'steps' => [
                    'Open the record and use its Print or Download button.',
                    'For paper, check the print dialog’s paper size and set Scale to 100% (Actual size), not Fit to page, so margins and QR codes stay accurate.',
                ],
            ],
            [
                'id'    => 'verify-document',
                'title' => 'Verify a document',
                'steps' => [
                    'Scan the QR code on the document with a phone camera, or open the verification link printed under it.',
                    'Check that the page shows the same control number, name and dates as the paper.',
                    'A result of authentic means the document matches what Atlas issued. A mismatch or a not-found result means you should not rely on the paper copy.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'The QR shows a document that differs from my copy.', 'a' => 'Treat the copy as invalid and ask the issuing office to reissue it.'],
        ],
        'related' => ['hr-document-requests', 'issuances'],
        'updated' => '2026-10-05',
    ],
];
