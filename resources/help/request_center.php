<?php

// Request Center (SWR-2026-0039). The staff guide and the requester guide are separate:
// the second one is public, so it must not describe staff screens.
return [
    [
        'slug'     => 'request-center',
        'title'    => 'Request Center',
        'group'    => 'student',
        'icon'     => 'DocumentTextIcon',
        'summary'  => 'Process requests for school records: queue, payment, walk-in counter, release, ARTA dashboard and settings.',
        'keywords' => ['request center', 'registrar', 'transcript', 'form 137', 'good moral', 'certification', 'document request', 'queue', 'walk-in', 'ticket', 'now serving', 'order of payment', 'official receipt', 'collections', 'arta', 'citizen charter', 'processing days', 'release'],
        'access'   => ['permissions' => ['request-center.process', 'request-center.manage', 'request-center.reports']],
        'route'    => 'request-center.queue.index',
        'audience' => ['Registrar', 'Records', 'Guidance', 'Accountant', 'Cashier', 'Campus Director'],
        'overview' => [
            'The Request Center handles requests for school records from alumni, their representatives, current students and personnel. Each document follows its own workflow, and each step belongs to a role. You see and act on the steps that belong to your role.',
            'The ARTA clock starts when the office receives a request. It stops while a request is returned to the requester and while the office waits for payment. Finished documents are released in person.',
        ],
        'flow' => ['Filed', 'Received', 'Reviewed', 'Order of payment', 'Paid', 'Prepared', 'Released'],
        'tasks' => [
            [
                'id'    => 'process-request',
                'title' => 'Process a request',
                'who'   => 'Registrar, Guidance, Records',
                'steps' => [
                    'Open Request Queue. Needs my action lists what is waiting for your role, the most urgent due date first. Choose a request.',
                    'Open each requirement and press Verify once it is correct. A request cannot be released while a file is unverified.',
                    'Press Receive request. This starts the ARTA clock and sets the due dates.',
                    'Under each document, press Done for the step that is yours.',
                    'If something is missing or unclear, press Return to requester and give a reason they can act on. The clock stops until they reply.',
                    'If a document cannot be issued, press Disapprove under it and give the reason. The requester reads it.',
                ],
                'tip' => 'For a requester without email, record their reply under Reply received at the counter.',
            ],
            [
                'id'    => 'release',
                'title' => 'Release the finished document',
                'who'   => 'Records',
                'steps' => [
                    'Open the Ready for release tab and choose the request.',
                    'Check the claimant and their ID, and an authorization letter if they claim for someone else.',
                    'Enter who claimed it and the ID presented, then press Mark as released. The requester can then answer the satisfaction survey.',
                ],
            ],
            [
                'id'    => 'walk-in-request',
                'title' => 'File for a walk-in requester',
                'who'   => 'Registrar',
                'steps' => [
                    'In Request Queue, press Add walk-in request.',
                    'Choose the series: Alumni, Current student or Internal. Enter the name, contact number and, if they have one, an email address for updates.',
                    'Choose the documents and the purpose, check the ID and other requirements at the counter, and press Add request.',
                ],
            ],
            [
                'id'    => 'payments',
                'title' => 'Order of payment and receipts',
                'who'   => 'Accountant, Cashier',
                'steps' => [
                    'The Accountant opens the request and presses Done on the order of payment step. This creates the numbered order, which can be printed for the payer.',
                    'The Cashier opens the request, enters the official receipt number and the amount paid, and presses Done.',
                    'Collections lists the orders for a date range. Paid orders count on their receipt date. Use Export to Excel for a copy.',
                ],
                'tip' => 'The system records the official receipt. It does not issue one or take online payment.',
            ],
            [
                'id'    => 'serve-walk-ins',
                'title' => 'Serve the walk-in queue',
                'steps' => [
                    'Open Counter and choose your window.',
                    'To give a ticket, choose the window it is for, add the request number if they have one, tick Priority for a senior citizen, person with disability or pregnant person, and press Issue ticket. Print it from the message that appears.',
                    'Press Call next. Priority tickets are called first.',
                    'When finished press Done. Call again repeats the call, Did not come skips the ticket, and Send moves it to another window.',
                    'Each window serves one ticket at a time. Ticket numbers start again every day.',
                ],
            ],
            [
                'id'    => 'now-serving',
                'title' => 'Set up the Now serving screen',
                'who'   => 'Registrar',
                'steps' => [
                    'In Request Center Settings, find Queue windows and open the Now serving address on the waiting room screen. It needs no sign-in.',
                    'Press Turn sound on once on that screen if you want a chime.',
                    'Keep the address private. If it was shared, press Make a new screen address and open the new one on the screen.',
                ],
            ],
            [
                'id'    => 'arta-dashboard',
                'title' => 'Read the ARTA dashboard',
                'who'   => 'Registrar, Campus Director',
                'steps' => [
                    'Open ARTA Dashboard and choose the month. It covers requests released in that month, and what is overdue now.',
                    'A request is on time only if every document in it was ready by its own due date.',
                    'Time used by document compares the working days taken with the days committed. Needs attention lists what is overdue or due today.',
                    'Service quality and Citizen\'s Charter figures come from the satisfaction survey. Press Export to Excel for a report.',
                ],
            ],
            [
                'id'    => 'set-up-documents',
                'title' => 'Change documents, fees and workflow',
                'who'   => 'Registrar, Administrator',
                'steps' => [
                    'Open Request Center Settings and choose a document, or press Add document.',
                    'Set the fee, ARTA class, processing days, who can request it and the requirements. Reset to default returns the Citizen\'s Charter values.',
                    'Arrange the workflow steps, the type of each step and the role that handles it, then press Save changes. Changes apply to new requests only.',
                    'Before first use, set Next request numbers to continue from your spreadsheet.',
                    'The public form is closed until you tick Open the public request form under Public form and save.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A request is in All requests but I have no button.', 'a' => 'Its current step belongs to another role. The list under each document shows who has it.'],
            ['q' => 'Release is not offered.', 'a' => 'Every document must be prepared, every requirement verified, and the release step must belong to your role.'],
            ['q' => 'The requester lost the tracking link.', 'a' => 'They can press Find my requests on the public form. If the link reached the wrong person, open the request and press Cancel the old tracking link and email a new one.'],
            ['q' => 'Call next says to finish the current ticket.', 'a' => 'That window already has a ticket being served. Press Done or Did not come first.'],
            ['q' => 'The Now serving screen says it is reconnecting.', 'a' => 'Check the screen\'s internet connection, then reload it. If the address was replaced, open the new one from Settings.'],
        ],
        'related' => ['requesting-school-records'],
        'routes'  => ['request-center.queue.*', 'request-center.counter.*', 'request-center.collections.*', 'request-center.dashboard.*', 'request-center.settings.*'],
        'page_tasks' => [
            'request-center.queue.*'       => 'process-request',
            'request-center.counter.*'     => 'serve-walk-ins',
            'request-center.collections.*' => 'payments',
            'request-center.dashboard.*'   => 'arta-dashboard',
            'request-center.settings.*'    => 'set-up-documents',
        ],
        'tours' => [
            [
                'id' => 'rc-queue', 'title' => 'Tour: The request queue', 'summary' => 'Finding the next request to work on.',
                'routes' => ['request-center.queue.*'],
                'steps' => [
                    ['target' => 'rc-queue-tabs', 'title' => 'What needs you', 'body' => 'Needs my action shows the steps waiting for your role. The other tabs show ready, returned and all requests.'],
                    ['target' => 'rc-queue-search', 'title' => 'Search', 'body' => 'Type a request number or a name, then press Enter.'],
                    ['target' => 'rc-queue-list', 'title' => 'The list', 'body' => 'Sorted by due date. The last badge shows how much time is left. Choose a row to work on it.', 'side' => 'top'],
                    ['target' => 'rc-queue-walkin', 'title' => 'Walk-in requests', 'body' => 'File for someone at the counter.'],
                ],
            ],
            [
                'id' => 'rc-request', 'title' => 'Tour: Working on a request', 'summary' => 'Choose a request from the list first.',
                'routes' => ['request-center.queue.*'],
                'steps' => [
                    ['target' => 'rc-request-head', 'title' => 'The request', 'body' => 'Number, requester, purpose and due date, with the slip to print.', 'side' => 'left'],
                    ['target' => 'rc-request-files', 'title' => 'Requirements', 'body' => 'Open each file and press Verify once it is correct.', 'side' => 'left'],
                    ['target' => 'rc-request-items', 'title' => 'Documents and steps', 'body' => 'The highlighted step is the current one. Press Done when it is yours.', 'side' => 'left'],
                    ['target' => 'rc-request-release', 'title' => 'Release', 'body' => 'Record who claimed the document and the ID shown.', 'side' => 'left'],
                    ['target' => 'rc-request-return', 'title' => 'Return to requester', 'body' => 'Ask for something missing. The ARTA clock stops until they reply.', 'side' => 'left'],
                ],
            ],
            [
                'id' => 'rc-counter', 'title' => 'Tour: The counter', 'summary' => 'Tickets and calling.',
                'routes' => ['request-center.counter.*'],
                'steps' => [
                    ['target' => 'rc-counter-windows', 'title' => 'Your window', 'body' => 'The windows your role serves. Choose yours.'],
                    ['target' => 'rc-counter-serving', 'title' => 'Now serving', 'body' => 'Call next, then Done, Call again or Did not come.'],
                    ['target' => 'rc-counter-issue', 'title' => 'Give a ticket', 'body' => 'Choose the window, tick Priority where it applies, then press Issue ticket.', 'side' => 'left'],
                    ['target' => 'rc-counter-waiting', 'title' => 'Waiting', 'body' => 'Tickets still to be called for this window, with a print link.', 'side' => 'left'],
                ],
            ],
            [
                'id' => 'rc-collections', 'title' => 'Tour: Collections', 'summary' => 'Orders of payment and receipts.',
                'routes' => ['request-center.collections.*'],
                'steps' => [
                    ['target' => 'rc-collections-range', 'title' => 'Dates', 'body' => 'Set the range and press Show.'],
                    ['target' => 'rc-collections-total', 'title' => 'Receipted', 'body' => 'The amount actually paid on receipts dated within the range.'],
                    ['target' => 'rc-collections-list', 'title' => 'The orders', 'body' => 'What was due, what was paid and the official receipt.', 'side' => 'top'],
                    ['target' => 'rc-collections-export', 'title' => 'Export', 'body' => 'Download the same list as an Excel file.'],
                ],
            ],
            [
                'id' => 'rc-dashboard', 'title' => 'Tour: ARTA dashboard', 'summary' => 'What each figure means.',
                'routes' => ['request-center.dashboard.*'],
                'steps' => [
                    ['target' => 'rc-dash-month', 'title' => 'Month and export', 'body' => 'Choose the month, or download it as an Excel report.'],
                    ['target' => 'rc-dash-cards', 'title' => 'At a glance', 'body' => 'On-time rate, average processing time, what is overdue now and client satisfaction.'],
                    ['target' => 'rc-dash-releases', 'title' => 'Releases', 'body' => 'On time and late for recent months, and the time used by each document.', 'side' => 'top'],
                    ['target' => 'rc-dash-quality', 'title' => 'Survey results', 'body' => 'Service quality scores and Citizen\'s Charter awareness.', 'side' => 'top'],
                    ['target' => 'rc-dash-attention', 'title' => 'Needs attention', 'body' => 'Requests that are overdue or due today.', 'side' => 'top'],
                ],
            ],
            [
                'id' => 'rc-settings', 'title' => 'Tour: Settings', 'summary' => 'Documents, workflow, windows and numbering.',
                'routes' => ['request-center.settings.*'],
                'steps' => [
                    ['target' => 'rc-set-list', 'title' => 'Documents', 'body' => 'Choose one to edit it.', 'side' => 'right'],
                    ['target' => 'rc-set-details', 'title' => 'Fee, days and requirements', 'body' => 'Defaults follow the Citizen\'s Charter.'],
                    ['target' => 'rc-set-workflow', 'title' => 'Workflow', 'body' => 'Order the steps and give each a role, then Save changes.', 'side' => 'top'],
                    ['target' => 'rc-set-windows', 'title' => 'Windows and TV screen', 'body' => 'Counter windows and the private Now serving address.', 'side' => 'top'],
                    ['target' => 'rc-set-numbers', 'title' => 'Numbering', 'body' => 'Continue the sequence from your spreadsheet.', 'side' => 'top'],
                ],
            ],
        ],
        'updated' => '2026-12-14',
    ],
    [
        'slug'     => 'requesting-school-records',
        'title'    => 'Requesting a school record',
        'group'    => 'public',
        'icon'     => 'DocumentTextIcon',
        'summary'  => 'Ask for a transcript, certificate or other school record, follow its progress and claim it at the school.',
        'keywords' => ['request', 'transcript', 'form 137', 'good moral', 'certification', 'alumni', 'representative', 'tracking', 'claim', 'school record', 'registrar'],
        'access'   => [],
        'public'   => true,
        'route'    => 'request-center.public.create',
        'audience' => ['Students', 'Alumni', 'Parents and authorized representatives', 'Personnel'],
        'overview' => [
            'Alumni, parents and authorized representatives can file on the public request form without an account. Current students file in the Student Portal, and personnel under My Record Requests.',
            'Nothing is paid online. You pay at the school cashier when your request reaches payment, and you claim the finished document in person.',
        ],
        'tasks' => [
            [
                'id'    => 'file-without-account',
                'title' => 'File a request without an account',
                'who'   => 'Alumni, parents, representatives',
                'steps' => [
                    'On the request form, choose whether the record is for an alumnus or a current student, and say who you are.',
                    'Enter the scholar\'s name, batch year, your email address and contact number.',
                    'Choose the documents and give the purpose. The fee and the expected working days appear beside the form.',
                    'Attach each requirement as a PDF, JPG or PNG of 5 MB or less, 12 MB for all files together.',
                    'Agree to the privacy notice and press Email me a code. Enter the 6-digit code within 10 minutes, then press Submit request.',
                    'Keep the email with your tracking link.',
                ],
                'tip' => 'If you file for someone else, attach the authorization or proof of relationship that is asked for.',
            ],
            [
                'id'    => 'file-signed-in',
                'title' => 'File while signed in',
                'who'   => 'Students, personnel',
                'steps' => [
                    'Students: open Requests in the Student Portal. Personnel: open My Record Requests.',
                    'Press New request, choose the documents, give the purpose, attach anything asked for and press Submit request.',
                    'Choose a request in the list to see its progress.',
                ],
            ],
            [
                'id'    => 'track',
                'title' => 'Follow your request',
                'steps' => [
                    'Open the tracking link in your email, or choose your request when signed in. Where your request is shows each step.',
                    'If it was returned, read the note, attach only what needs replacing and press Send back to the office.',
                    'You can cancel only before the office receives it, or while it is returned to you.',
                    'Lost the link? Press Find my requests and enter the email address you filed with.',
                ],
            ],
            [
                'id'    => 'pay-and-claim',
                'title' => 'Pay and claim',
                'steps' => [
                    'When an order of payment is ready, print it and pay at the school cashier.',
                    'When your request is ready, claim it in person with a valid ID. A representative also brings the authorization letter.',
                    'After release, press Rate our service to answer the satisfaction survey. It takes one answer per request.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'The code did not arrive.', 'a' => 'Check the spam folder and that the address is spelled correctly. Wait a few minutes before asking for another: only three can be sent in ten minutes.'],
            ['q' => 'My file is refused.', 'a' => 'Use a PDF, JPG or PNG of 5 MB or less. All files together must be 12 MB or less.'],
            ['q' => 'When will it be ready?', 'a' => 'Each document shows its working days and due date once the office receives your complete requirements. The count stops while the office waits for your reply or your payment.'],
            ['q' => 'Can the document be emailed or mailed to me?', 'a' => 'Not at this time. Finished documents are released in person.'],
        ],
        'related' => [],
        'routes'  => ['request-center.public.*', 'request-center.my.*', 'student-portal.requests.*'],
        'page_tasks' => [
            'request-center.public.create' => 'file-without-account',
            'request-center.public.track'  => 'track',
            'request-center.public.find'   => 'track',
            'request-center.public.survey' => 'pay-and-claim',
            'request-center.my.*'          => 'file-signed-in',
            'student-portal.requests.*'    => 'file-signed-in',
        ],
        'tours' => [
            [
                'id' => 'rc-file', 'title' => 'Tour: Filing a request', 'summary' => 'The parts of the form.',
                'routes' => ['request-center.public.create'],
                'steps' => [
                    ['target' => 'rc-form-who', 'title' => 'Who the record is for', 'body' => 'Alumnus or current student, who you are, and how to reach you.'],
                    ['target' => 'rc-form-documents', 'title' => 'Documents and purpose', 'body' => 'Choose what you need. The files to attach appear below.', 'side' => 'top'],
                    ['target' => 'rc-form-summary', 'title' => 'Fee and submit', 'body' => 'Check the total, agree to the privacy notice, then ask for your email code.', 'side' => 'top'],
                    ['target' => 'rc-find-link', 'title' => 'Filed before?', 'body' => 'Get your tracking links emailed to you again.'],
                ],
            ],
            [
                'id' => 'rc-track', 'title' => 'Tour: Your tracking page', 'summary' => 'Progress, documents and what you can do.',
                'routes' => ['request-center.public.track'],
                'steps' => [
                    ['target' => 'rc-track-stub', 'title' => 'Your claim stub', 'body' => 'Your request number and its status.'],
                    ['target' => 'rc-track-timeline', 'title' => 'Where it is', 'body' => 'The steps done and the one in progress.', 'side' => 'top'],
                    ['target' => 'rc-track-documents', 'title' => 'Documents', 'body' => 'Fees and due dates, with where to claim.', 'side' => 'top'],
                    ['target' => 'rc-track-actions', 'title' => 'What you can do', 'body' => 'Print the slip or order of payment, cancel while allowed, or rate the service after release.', 'side' => 'top'],
                ],
            ],
            [
                'id' => 'rc-mine', 'title' => 'Tour: Your requests', 'summary' => 'Filing and following while signed in.',
                'routes' => ['request-center.my.*', 'student-portal.requests.*'],
                'steps' => [
                    ['title' => 'School record requests', 'body' => 'File here and follow each request until you claim it.'],
                    ['target' => 'rc-mine-new', 'title' => 'New request', 'body' => 'Choose the documents, give the purpose and submit.'],
                    ['target' => 'rc-mine-list', 'title' => 'Your list', 'body' => 'Choose a request to see its progress and print its slip.', 'side' => 'top'],
                ],
            ],
        ],
        'updated' => '2026-12-14',
    ],
];
