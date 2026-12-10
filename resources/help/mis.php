<?php

/** MIS & ICT. */
return [
    [
        'slug'     => 'it-job-requests',
        'title'    => 'IT job requests',
        'group'    => 'mis',
        'icon'     => 'WrenchScrewdriverIcon',
        'summary'  => 'Ask MIS for ICT help, follow it through approval and assessment, and rate the service when it is done.',
        'keywords' => ['it job request', 'itjr', 'ict', 'technical assistance', 'event', 'hardware', 'software', 'network', 'account access', 'repair', 'csm', 'rate', 'priority', 'queue'],
        'access'   => ['permissions' => ['it.requests.view', 'it.requests.manage']],
        'route'    => 'jobrequests.index',
        'audience' => ['All employees', 'Division chiefs', 'Campus Director', 'MIS'],
        'overview' => [
            'An IT job request is how you ask MIS for ICT support: equipment trouble, software, network or account access, technical assistance at an event, or posting content. Your request goes to your Division Chief, then to the Campus Director, and then MIS assesses it, sets its priority and assigns someone.',
        ],
        'flow' => ['You file', 'Division Chief approves', 'Campus Director approves', 'MIS assesses and acts', 'You confirm and rate'],
        'tasks' => [
            [
                'id'    => 'file-itjr',
                'title' => 'File a request',
                'who'   => 'Employees',
                'steps' => [
                    'Open IT Job Requests and choose + New Request.',
                    'Select the request type, then give it a title, describe the problem in the description, and set the urgency. MIS may adjust the final priority based on workload.',
                    'For technical assistance at an event, enter the date of the event. File at least 2 days ahead; later requests may not be accommodated.',
                    'Save. The request goes to your Division Chief for approval, and MIS personnel are assigned by workload afterwards.',
                ],
            ],
            [
                'id'    => 'track-itjr',
                'title' => 'Track and confirm a request',
                'who'   => 'Employees',
                'steps' => [
                    'Use the status filter to follow requests: Pending DC Approval, Pending OCD Approval, In Progress, MIS Assessed, Acted by MIS, Completed, or Rejected by DC or OCD.',
                    'Open a request to see the assigned personnel and its progress tracking.',
                    'When MIS has acted, choose Confirm & Rate, sign with your PIN to confirm, and complete the client satisfaction rating.',
                ],
                'tip' => 'Your confirmation and rating close the request and feed the service satisfaction reports, so please complete them.',
            ],
            [
                'id'    => 'itjr-report',
                'title' => 'Export a report',
                'steps' => [
                    'Choose Generate PDF report, set the date range and category, and pick All requests or Requests I attended.',
                    'Choose Generate PDF, then Download PDF.',
                ],
            ],
            [
                'id'    => 'itjr-mis-queue',
                'title' => 'Work the queue',
                'who'   => 'MIS',
                'steps' => [
                    'Open Queue to see approved requests with their priority and time in queue.',
                    'Use Change Priority where needed, and choose Assess to open the MIS assessment, assign personnel and record the action taken.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'My request is stuck at Pending DC Approval.', 'a' => 'It is waiting for your Division Chief. Ask them to open Approvals. If your division has no chief assigned, tell HR.'],
            ['q' => 'The Confirm & Rate button is missing.', 'a' => 'It appears only after MIS has acted on the request. Until then the request is still in progress.'],
        ],
        'related' => ['mis-dashboard', 'approvals-inbox', 'csm-feedback'],
        'routes'  => ['jobrequests.*'],
        'page_tasks' => [
            'jobrequests.create' => 'file-itjr',
            'jobrequests.queue'  => 'itjr-mis-queue',
        ],
        'tours' => [
            [
                'id'      => 'it-job-requests',
                'title'   => 'Tour: IT job requests',
                'summary' => 'The main controls on the IT Job Requests list.',
                'routes'  => ['jobrequests.index'],
                'steps'   => [
                    ['target' => null, 'title' => 'IT job requests', 'body' => 'File ICT support requests here and follow each one from approval to completion. This tour points out the main controls.'],
                    ['target' => 'new-request', 'title' => 'File a new request', 'body' => 'Choose + New Request to open the form, pick the request type and urgency, and submit it for your Division Chief’s approval.'],
                    ['target' => 'filters', 'title' => 'Find a request', 'body' => 'Search by text, filter by category or status, or tick Show All to list every request at once.'],
                    ['target' => 'export-report', 'title' => 'Export a report', 'body' => 'Generate a PDF report of requests for a date range and category.'],
                    ['target' => 'request-table', 'title' => 'Track and act', 'body' => 'Each row shows the status and, once work starts, the priority. Open a request for its progress, and use Confirm & Rate after MIS has acted.'],
                ],
            ],
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'mis-dashboard',
        'title'    => 'MIS dashboard',
        'group'    => 'mis',
        'icon'     => 'ChartBarIcon',
        'summary'  => 'IT job request performance, client satisfaction, staff workload and device health in one view.',
        'keywords' => ['mis dashboard', 'analytics', 'workload', 'sqd', 'trend', 'device risk', 'computer laboratories'],
        'access'   => ['permissions' => ['it.requests.manage']],
        'route'    => 'mis.dashboard',
        'audience' => ['MIS'],
        'overview' => [
            'The MIS dashboard shows a month of IT job request activity: status breakdown, a twelve-month trend, top categories, satisfaction scores per dimension (1 to 5, with not-applicable answers excluded), and each MIS staff member’s workload, handled count, pending confirmations and average rating. A fleet section shows the live Atlas Sentinel snapshot, which is not limited to the chosen month.',
        ],
        'tasks' => [
            [
                'id'    => 'read-mis-dashboard',
                'title' => 'Read the dashboard',
                'steps' => [
                    'Pick the month at the top. A banner tells you how many requests are waiting for client confirmation and rating.',
                    'Use View all to jump to the request list, and View Atlas Sentinel Health Dashboard for device detail.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['it-job-requests', 'atlas-sentinel'],
        'routes'  => ['mis.dashboard'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'error-reports',
        'title'    => 'Error reports (MIS)',
        'group'    => 'mis',
        'icon'     => 'ExclamationTriangleIcon',
        'summary'  => 'Review, assign and resolve the problems users report, and track your own reports.',
        'keywords' => ['error report', 'bug', 'screenshot', 'priority', 'resolve', 'assigned', 'err', 'my error reports'],
        'access'   => ['permissions' => ['error-reports.manage']],
        'route'    => 'error-reports.index',
        'audience' => ['MIS', 'Everyone (own reports)'],
        'overview' => [
            'Every report carries the page address, the browser, the user’s description and a screenshot, plus a reference number in the form ERR-2026-0001. MIS sets a priority, assigns it, records the action taken and resolves it. Reporters can see the response on My Error Reports.',
        ],
        'tasks' => [
            [
                'id'    => 'triage-report',
                'title' => 'Triage and resolve a report',
                'who'   => 'MIS',
                'steps' => [
                    'Open Error Reports. Filter by status (Open, In Progress, Resolved) or priority (Critical, High, Medium), or search.',
                    'Open a report to see the description, page, browser and screenshot.',
                    'Set the status and priority, assign someone, and describe the action taken so the reporter understands the outcome.',
                    'Choose Save Changes. Use Print Log for a printable list, and Reports Dashboard for trends.',
                ],
            ],
            [
                'id'    => 'my-reports',
                'title' => 'Check your own reports',
                'steps' => [
                    'Open My Error Reports to see each report’s status, priority, who it is assigned to and MIS’s action taken.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['reporting-a-problem', 'it-job-requests'],
        'routes'  => ['error-reports.*'],
        'page_tasks' => [
            'error-reports.index' => 'triage-report',
            'error-reports.my'    => 'my-reports',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'software-requests',
        'title'    => 'Software requests',
        'group'    => 'mis',
        'icon'     => 'WrenchScrewdriverIcon',
        'summary'  => 'Ask for a new module, an enhancement or a change to an existing feature, and follow it until it is released.',
        'keywords' => ['software request', 'new module', 'enhancement', 'modification', 'flowchart', 'development', 'swr', 'request a feature', 'system change'],
        'access'   => ['permissions' => [], 'roles' => []],
        'route'    => 'software-requests.index',
        'audience' => ['Everyone', 'Administrators (queue)'],
        'overview' => [
            'Use Software Requests when you need something built or changed in the MIS. Each request gets a reference number in the form SWR-2026-0001. The MIS team reviews an analysis of your request, may ask you a question, and tells you when it is approved, deferred or declined. You are notified again when it moves to In development, and you can follow progress until it is released.',
        ],
        'tasks' => [
            [
                'id'    => 'file-request',
                'title' => 'File a request',
                'steps' => [
                    'Open Software Requests and choose New request.',
                    'Pick what you need: New module, Enhancement or Modification. For the last two, choose the module it is about.',
                    'Write a clear title and describe what should happen, who uses it and why it is needed.',
                    'Attach your flowchart as a PNG, JPEG, WebP or PDF (up to 4 MB each, six files at most). You can drag files in or paste an image.',
                    'Choose Send request. You are taken to the request page, where you can follow it.',
                ],
                'tip' => 'A flowchart of the steps you want makes the biggest difference to how quickly a request can be reviewed.',
            ],
            [
                'id'    => 'answer-question',
                'title' => 'Answer a question from the MIS team',
                'steps' => [
                    'When a request shows Needs info, open it and read the note at the top.',
                    'Write your answer under Reply to the MIS team and choose Send reply. The request goes back into review.',
                ],
            ],
            [
                'id'    => 'review-queue',
                'title' => 'Review the queue',
                'who'   => 'Administrators',
                'steps' => [
                    'Open Software Request Queue and choose a request under Needs review.',
                    'Read the analysis: summary, overlap with existing modules, the flow, impact, risks and open questions.',
                    'Edit the implementation plan if needed, then choose Approve, Ask for clarification, Defer or Decline. Declining or asking for clarification needs a note for the requester.',
                    'Approved requests are queued for Claude Code to pick up. Nothing is built or deployed until you start it.',
                ],
                'tip' => 'Managers get an email and an in-app notification for each new request, and the sidebar shows a badge while requests are waiting for review.',
            ],
            [
                'id'    => 'update-status',
                'title' => 'Update the status of a decided request',
                'who'   => 'Administrators',
                'steps' => [
                    'Open an approved, in-development, released or declined request from the queue tabs.',
                    'Under Update status, choose the next step: Mark in development, Mark released, Back to Approved, Defer, Decline or Reopen for review.',
                    'Add a note (required for Defer, Decline, Back to Approved and reopening) and confirm.',
                ],
                'tip' => 'The change is added to the request history and the requester is notified, except when you send a request back to Approved. Deferred and declined requests are no longer offered to Claude Code.',
            ],
        ],
        'problems' => [
            ['q' => 'My attachment is rejected.', 'a' => 'Only PNG, JPEG, WebP and PDF files up to 4 MB can be attached. Export large diagrams as a smaller image or a PDF.'],
            ['q' => 'The request says In review for a long time.', 'a' => 'The MIS administrator decides each request personally. You are notified by email and in the app as soon as there is a decision or a question.'],
        ],
        'related' => ['error-reports', 'it-job-requests'],
        'routes'  => ['software-requests.*'],
        'page_tasks' => [
            'software-requests.create'       => 'file-request',
            'software-requests.manage.queue' => 'review-queue',
        ],
        'updated' => '2026-10-26',
    ],
    [
        'slug'     => 'csm-feedback',
        'title'    => 'Client satisfaction feedback (CSM)',
        'group'    => 'mis',
        'icon'     => 'StarIcon',
        'summary'  => 'How the satisfaction survey works, the office QR codes, and the feedback dashboard.',
        'keywords' => ['csm', 'client satisfaction', 'feedback', 'survey', 'qr', 'arta', 'sqd', 'citizen charter', 'rating'],
        'access'   => ['permissions' => ['csm.view']],
        'route'    => 'csm.dashboard',
        'audience' => ['Administrators', 'MIS', 'Office heads'],
        'overview' => [
            'Client satisfaction measurement collects ARTA-aligned feedback after services. It appears as a rating step after request types such as IT job requests, and as an anonymous walk-in survey that clients reach by scanning a QR code placed at each office.',
            'On the dashboard, averages per service quality dimension use a 1 to 5 scale and leave not-applicable answers out.',
        ],
        'tasks' => [
            [
                'id'    => 'answer-survey',
                'title' => 'Rate a service',
                'who'   => 'Requesters',
                'steps' => [
                    'When a request is completed, open it and complete the rating prompt.',
                    'Answer each question, using N/A where one does not apply.',
                ],
            ],
            [
                'id'    => 'office-qr',
                'title' => 'Get an office QR code',
                'who'   => 'Administrators, MIS',
                'steps' => [
                    'Open CSM Feedback, then Office QR Codes, and choose View QR on the office.',
                    'Copy the public survey link, or choose Download Printable PDF and post it at the office. Regenerate QR if a code must be replaced.',
                ],
            ],
            [
                'id'    => 'read-csm',
                'title' => 'Read the feedback dashboard',
                'who'   => 'Administrators, MIS',
                'steps' => [
                    'Open CSM Feedback. The top shows total responses, this month’s responses, the average score and modules covered.',
                    'Charts show responses by office and by module, a twelve-month trend, scores per dimension, the adjectival distribution, client type and awareness of the Citizen’s Charter.',
                    'Use View All Feedback to read individual responses.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['it-job-requests'],
        'routes'  => ['csm.dashboard', 'csm.list', 'csm.show', 'csm.offices.index'],
        'page_tasks' => [
            'csm.offices.index' => 'office-qr',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'equipment-inventory',
        'title'    => 'ICT equipment inventory',
        'group'    => 'mis',
        'icon'     => 'ComputerDesktopIcon',
        'summary'  => 'Register ICT equipment, enroll devices with the Sentinel agent, and scan serial numbers.',
        'keywords' => ['equipment', 'inventory', 'ict', 'enrollment token', 'bulk enrollment', 'serial', 'barcode', 'qr', 'device', 'property'],
        'access'   => ['permissions' => ['it.equipment.view']],
        'route'    => 'ict-equipments.index',
        'audience' => ['MIS'],
        'overview' => [
            'The inventory lists every ICT equipment record with its owner and room. Enrolling a computer with the Atlas Sentinel agent links it to its record so its health, alerts and backups show up in Sentinel.',
        ],
        'tasks' => [
            [
                'id'    => 'add-equipment',
                'title' => 'Add equipment',
                'steps' => [
                    'Open Equipment Inventory and choose Add Equipment.',
                    'Fill in the details. To fill the serial number quickly, scan the barcode or QR on the device.',
                ],
            ],
            [
                'id'    => 'enroll-device',
                'title' => 'Enroll a device',
                'steps' => [
                    'Choose Generate Enrollment Token for a single device, or Bulk Enrollment for many.',
                    'Enter the token in the Sentinel agent installed on the computer. The device then appears in Sentinel with its record.',
                ],
                'tip' => 'Treat enrollment tokens like passwords. Generate them when you need them and do not share them in chat.',
            ],
        ],
        'problems' => [],
        'related' => ['atlas-sentinel', 'ict-pms'],
        'routes'  => ['ict-equipments.*'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'computer-labs',
        'title'    => 'Computer laboratories',
        'group'    => 'mis',
        'icon'     => 'BuildingLibraryIcon',
        'summary'  => 'See laboratory schedules, request a lab for a class or activity, and approve or swap bookings.',
        'keywords' => ['computer lab', 'laboratory', 'booking', 'schedule', 'request lab use', 'transfer', 'swap rooms', 'sync class schedules', 'print schedule'],
        'access'   => ['permissions' => ['it.equipment.view', 'computer_labs.book', 'computer_labs.manage']],
        'route'    => 'computer-labs.index',
        'audience' => ['Faculty', 'MIS', 'CID Chief'],
        'overview' => [
            'The computer laboratory calendar shows each laboratory’s schedule. Colors mark the subject or activity, and a dashed border marks a booking that is still pending. A room becomes a computer laboratory when its type is set under Data Management, Rooms.',
        ],
        'tasks' => [
            [
                'id'    => 'request-lab',
                'title' => 'Request a laboratory',
                'who'   => 'Faculty',
                'steps' => [
                    'Open Computer Laboratories and choose Request Lab Use.',
                    'Pick the laboratory, date, start and end time, the activity or subject and the purpose.',
                    'Submit. If the laboratory is vacant for that time, the form says so. A conflicting booking is blocked automatically.',
                ],
            ],
            [
                'id'    => 'approve-lab',
                'title' => 'Approve, transfer or swap',
                'who'   => 'MIS, CID Chief',
                'steps' => [
                    'Use Approve or Reject on a pending request.',
                    'Choose Transfer to move a booking to another laboratory, or Swap Rooms Instead when two classes should exchange rooms.',
                    'Choose Sync Class Schedules to pull in the class schedule, and Submit for Approval to send the schedule for approval. Print Schedule gives a formal printout.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A laboratory is missing from the list.', 'a' => 'Set the room’s type to computer laboratory in Data Management, Rooms.'],
        ],
        'related' => ['faculty-loading', 'org-structure'],
        'routes'  => ['computer-labs.*'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'atlas-sentinel',
        'title'    => 'Atlas Sentinel',
        'group'    => 'mis',
        'icon'     => 'ServerStackIcon',
        'summary'  => 'Device health, remote help sessions and scheduled document backups for enrolled computers.',
        'keywords' => ['sentinel', 'health', 'risk', 'remote help', 'anydesk', 'backup', 'google drive', 'agent', 'device', 'alerts'],
        'access'   => ['permissions' => ['it.equipment.view', 'atlas.sentinel.remote-help.manage']],
        'route'    => 'atlas-sentinel.health-dashboard',
        'audience' => ['MIS'],
        'overview' => [
            'Atlas Sentinel is the agent on enrolled computers and the pages that read from it. The Health Dashboard lists each device with its owner or room, health score, risk, version, status, open alerts and last check-in. Remote Help handles attended remote sessions. Device Backups schedules document backups to Google Drive.',
        ],
        'tasks' => [
            [
                'id'    => 'review-health',
                'title' => 'Review device health',
                'steps' => [
                    'Open Sentinel and sort by risk. A device flagged as likely offline after a failed update shows the last update detail.',
                    'Open a device to see its score history and open alerts. View Agent Specs shows the agent’s details.',
                ],
            ],
            [
                'id'    => 'remote-help',
                'title' => 'Handle a remote help request',
                'steps' => [
                    'Open Remote Help. Requests raised from the Sentinel tray on a computer appear here and the list refreshes every 10 seconds.',
                    'Choose Claim on a waiting request. Atlas shows the AnyDesk ID and a button to launch AnyDesk.',
                    'The user on the computer is asked to click Accept before the session starts. Choose Done when finished.',
                ],
                'tip' => 'When remote help is disabled in settings, the page says so at the top and no new sessions can start.',
            ],
            [
                'id'    => 'device-backups',
                'title' => 'Schedule document backups',
                'steps' => [
                    'Open Device Backups and choose Add device to schedule.',
                    'Select the enrolled device and set the frequency (Daily or Weekly), the day of the week for weekly, the hour after which the run starts, the maximum file size and whether to include the Downloads folder.',
                    'Use Back up now to queue a manual run, Pause backups or Resume backups to control a schedule, and Open Drive folder to see the files.',
                ],
                'tip' => 'The run starts on the device’s first check-in after the chosen hour. Removing a device from the schedule stops new backups; files already in Google Drive are kept.',
            ],
        ],
        'problems' => [],
        'related' => ['equipment-inventory', 'ict-pms'],
        'routes'  => ['atlas-sentinel.*'],
        'page_tasks' => [
            'atlas-sentinel.health-dashboard' => 'review-health',
            'atlas-sentinel.remote-help.index' => 'remote-help',
            'atlas-sentinel.backups.index'     => 'device-backups',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'ict-pms',
        'title'    => 'ICT preventive maintenance (PMS)',
        'group'    => 'mis',
        'icon'     => 'ClipboardDocumentCheckIcon',
        'summary'  => 'Plan and record scheduled maintenance for ICT equipment by location or by device.',
        'keywords' => ['pms', 'preventive maintenance', 'schedule', 'equipment', 'quarterly', 'monthly', 'bi-annual', 'office', 'area'],
        'access'   => ['permissions' => ['it.equipment.view']],
        'route'    => 'ict-pms.index',
        'audience' => ['MIS', 'Campus Director'],
        'overview' => [
            'A preventive maintenance schedule covers an office or area for a school year at a set frequency: Monthly, Quarterly, Bi-Annual or Annually. You attach equipment to the schedule individually or by location, and track it from Pending to Ongoing to Completed. Completed work is signed off by the Campus Director through the Approvals inbox.',
        ],
        'tasks' => [
            [
                'id'    => 'add-pms',
                'title' => 'Create a schedule',
                'steps' => [
                    'Open PMS and choose Add Schedule.',
                    'Enter the title, school year, office or area, frequency and the scheduled dates, and add remarks if needed.',
                    'Open View Equipment on the schedule, then Add Equipment, and select devices individually or by location.',
                ],
            ],
            [
                'id'    => 'track-pms',
                'title' => 'Track and complete',
                'steps' => [
                    'Filter schedules by status or frequency, or search.',
                    'Update the status as work is done. Completed schedules go to the Campus Director for sign-off.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['equipment-inventory', 'atlas-sentinel'],
        'routes'  => ['ict-pms.*'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'atlas-monitoring',
        'title'    => 'Module monitor, WatchTower and workspace sync',
        'group'    => 'mis',
        'icon'     => 'CpuChipIcon',
        'summary'  => 'Platform health for MIS: per-module usage and maturity, live telemetry, and Google account corrections.',
        'keywords' => ['module monitor', 'watchtower', 'telemetry', 'pulse', 'slow queries', 'exceptions', 'queue', 'cloudwatch', 'workspace sync', 'google workspace', 'proposal', 'scan'],
        'access'   => ['permissions' => ['atlas.modules.view', 'atlas.watchtower.view', 'atlas.workspace-sync.view']],
        'route'    => 'atlas.modules.index',
        'audience' => ['MIS', 'Administrators'],
        'overview' => [
            'Three tools for keeping Atlas healthy. Module Monitor shows each module’s health, maturity score and recent activity. WatchTower shows live application telemetry and AWS metrics. Workspace Sync keeps official Google accounts consistent with employee and student records.',
        ],
        'tasks' => [
            [
                'id'    => 'module-monitor',
                'title' => 'Read the module monitor',
                'steps' => [
                    'Open Module Monitor and filter by health or maturity. Each module shows recent records and last activity; click one for its detail and maturity radar.',
                    'Use Module Settings to record the version, SLA hours, owner and notes. The summary includes pending approvals, queue backlog, notifications sent and SLA compliance.',
                ],
            ],
            [
                'id'    => 'watchtower',
                'title' => 'Use WatchTower',
                'steps' => [
                    'Open WatchTower. It shows queue throughput, slow requests, exceptions and slow queries from the last hours, with the method, path, duration and when.',
                    'The infrastructure section shows load balancer, web and worker service, and database figures from AWS. If those are unavailable, use the CloudWatch dashboard directly.',
                ],
                'tip' => 'If a banner says WatchTower is disabled, no new telemetry is being recorded.',
            ],
            [
                'id'    => 'workspace-sync',
                'title' => 'Review Google account corrections',
                'steps' => [
                    'Open Workspace Sync and choose Run Scan to look for mismatches.',
                    'Each proposal shows the person, current email, proposed email, org unit and a confidence level. Choose Approve to apply it, or Reject.',
                ],
                'tip' => 'Nothing is changed until you approve a proposal.',
            ],
        ],
        'problems' => [],
        'related' => ['atlas-sentinel', 'mis-dashboard'],
        'routes'  => ['atlas.modules.*', 'atlas.watchtower.*', 'atlas.workspace-sync.*'],
        'page_tasks' => [
            'atlas.modules.index'        => 'module-monitor',
            'atlas.watchtower.index'     => 'watchtower',
            'atlas.workspace-sync.index' => 'workspace-sync',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'privacy-and-terms',
        'title'    => 'Privacy notice and terms of use',
        'group'    => 'mis',
        'icon'     => 'ScaleIcon',
        'summary'  => 'Publish the Privacy Notice, Terms of Use and optional consents, and see who has accepted them.',
        'keywords' => ['privacy', 'terms', 'consent', 'agreement', 'data privacy', 'publicity', 'policy'],
        'access'   => ['permissions' => ['policies.manage']],
        'route'    => 'admin.policies.index',
        'audience' => ['Privacy officer', 'Administrators'],
        'overview' => [
            'Employees and Student Portal users are asked to read the Privacy Notice and agree to the Terms of Use. Nobody is asked anything until a document is published. Optional choices, such as publicity, are always up to the person.',
        ],
        'tasks' => [
            [
                'id'    => 'edit',
                'title' => 'Edit a document',
                'steps' => [
                    'Open Privacy & Terms and choose a document.',
                    'Change the draft. The preview shows how people will see it. Choose Save draft; users see nothing until you publish.',
                    'Replace every highlighted blank, including its double square brackets.',
                ],
            ],
            [
                'id'    => 'publish',
                'title' => 'Publish a version',
                'steps' => [
                    'Save the draft, then choose Publish.',
                    'Set the date from which a response is required. Before that date people can choose Remind me later.',
                    'For a later version, turn off People must accept again only for small corrections.',
                ],
                'tip' => 'A published version cannot be edited. To correct it, publish a new one.',
            ],
            [
                'id'    => 'change',
                'title' => 'Change the required date or withdraw a document',
                'steps' => [
                    'Open the document. The In effect box shows the published version.',
                    'Choose Change date to give people more or less time. It applies to everyone who has not yet accepted.',
                    'Choose Withdraw to stop asking for the document. Past versions and responses are kept.',
                ],
                'tip' => 'Publishing again after a withdrawal asks everyone to accept again.',
            ],
            [
                'id'    => 'follow-up',
                'title' => 'See who has accepted',
                'steps' => [
                    'Choose Who has agreed, then pick Employees or Students.',
                    'Filter to Not yet to follow people up, or choose Export CSV. The export also shows each person’s optional choices.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'The Publish button is greyed out.', 'a' => 'Save the draft first, fill in every blank, and make sure the text differs from the last version.'],
        ],
        'related' => [],
        'routes'  => ['admin.policies.*'],
        'page_tasks' => [
            'admin.policies.edit'       => 'edit',
            'admin.policies.compliance' => 'follow-up',
        ],
        'updated' => '2026-12-11',
    ],
];
