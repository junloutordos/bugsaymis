<?php

/** Student services. */
return [
    [
        'slug'     => 'registrar',
        'title'    => 'Registrar: students, enrollment and promotion',
        'group'    => 'student',
        'icon'     => 'AcademicCapIcon',
        'summary'  => 'Student records, enrollment and section assignment, academic policies, transcripts, year-end promotion and analytics.',
        'keywords' => ['registrar', 'student', 'enrollment', 'section', 'assign', 'pisay id', 'lrn', 'withdraw', 'enrollment period', 'application', 'academic policy', 'transcript', 'report card', 'promotion', 'retention', 'honors', 'analytics', 'id card', 'transfer section', 'sort', 'a-z', 'male female', 'all caps'],
        'access'   => ['permissions' => ['students.enrollment.view', 'students.enrollment.manage', 'students.policies.manage', 'students.transcript.view', 'students.promotion.process', 'students.analytics.view'], 'roles' => ['Registrar']],
        'route'    => 'registrar.enrollment.index',
        'audience' => ['Registrar'],
        'overview' => [
            'Students are enrolled first and assigned to a section second. A student can be enrolled without a section and shows as pending placement until the Registrar assigns one. The Students list is the master record of each learner, and the sections list is read from the section assignments.',
        ],
        'tasks' => [
            [
                'id'    => 'enroll-student',
                'title' => 'Enroll a student',
                'steps' => [
                    'Open Registrar, then Enrollment. Choose Add Student for a walk-in, or review an online application under Enrollment Applications.',
                    'Choose the enrollment type (Returning, Transferee or Returnee), the date and any notes such as scholarship status.',
                    'Assign the section. Use Assign by Grade List for a whole section, Transfer section to move a student, and Bulk Import for many at once. Enrollment Periods opens and closes the enrollment window.',
                ],
                'tip' => 'Enrollment status can be Enrolled, Dropped, Transferred Out or On Leave, and the list also shows each student’s clearance.',
            ],
            [
                'id'    => 'review-application',
                'title' => 'Review an enrollment application',
                'steps' => [
                    'Open Enrollment Applications and filter by status. Search by name, reference or LRN.',
                    'Choose Review on an application to evaluate it and accept or reject.',
                ],
            ],
            [
                'id'    => 'student-records',
                'title' => 'Maintain student records',
                'steps' => [
                    'Open Students and search by name, email, LRN or PISAY ID. Filter by section, grade or sex, and set the Sort toggle to A–Z or Male / Female; your choice is remembered and also orders the PDFs and Excel export.',
                    'Choose Edit to change details. Pending Update Requests lists changes students or parents asked for.',
                    'Print ID Card prints the CR-80 card, with the photo cropped in the editor first. Export gives an Excel file of the current scope.',
                    'Withdraw a student and tick the follow-up actions you want applied: remove them from active class record gradebooks, revoke Student Portal and mobile app access, and suspend their Google Workspace account.',
                ],
                'tip' => 'Student names are stored and shown in capital letters across Atlas.',
            ],
            [
                'id'    => 'policies-transcripts',
                'title' => 'Set policies, compute grades and print report cards',
                'steps' => [
                    'Academic Policies sets retention and exclusion triggers by number of failed subjects, the minimum GWA to promote and the honors cutoffs, globally or per school year, for junior or senior high.',
                    'Transcripts lists each student with subjects and standing. Choose Compute All Grades, then View or Report Card PDF. Lock finalizes a transcript.',
                ],
            ],
            [
                'id'    => 'promotion',
                'title' => 'Run year-end promotion',
                'steps' => [
                    'Open Promotion and choose the school year to promote from and to.',
                    'Review the preview: totals for Promoted, Retained, Excluded and No Grades. Click a standing badge to override an individual student.',
                    'Choose Confirm Year-End Promotion. This cannot be undone.',
                ],
            ],
            [
                'id'    => 'registrar-analytics',
                'title' => 'Read the analytics',
                'steps' => [
                    'Open Analytics for enrollment and demographic charts, including a geographic breakdown with a map that can be printed.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A student does not show in a section.', 'a' => 'They may be enrolled without a section. Look under pending placement in Enrollment and assign one.'],
        ],
        'related' => ['homeroom-advisory', 'student-clearance'],
        'routes'  => ['registrar.*', 'students.*'],
        'page_tasks' => [
            'registrar.enrollment.index'              => 'enroll-student',
            'registrar.enrollment-applications.index' => 'review-application',
            'students.index'                          => 'student-records',
            'registrar.academic-policies.index'       => 'policies-transcripts',
            'registrar.transcript.index'              => 'policies-transcripts',
            'registrar.promotion.index'               => 'promotion',
            'registrar.analytics.index'               => 'registrar-analytics',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'gate-attendance',
        'title'    => 'Gate attendance',
        'group'    => 'student',
        'icon'     => 'QrCodeIcon',
        'summary'  => 'Scan student IDs at the gate, log every scan, and notify parents by SMS or the mobile app.',
        'keywords' => ['gate', 'attendance', 'scanner', 'kiosk', 'barcode', 'pisay id', 'guard', 'pin', 'sms', 'parent', 'notification', 'device', 'logs'],
        'access'   => ['permissions' => ['students.attendance.view', 'students.attendance.scan'], 'roles' => ['Administrator']],
        'route'    => 'student-attendance.logs.index',
        'audience' => ['Security guards', 'Registrar', 'Administrators'],
        'overview' => [
            'Students scan the barcode on their PISAY ID at the gate. Every scan is logged as a time in or time out with the gate, device and operator. Logs are never edited or deleted. A registered parent contact is notified of each scan, by SMS or in the mobile app.',
            'Gate devices are registered. A device in guard mode is unlocked by a guard with a six-digit PIN. PINs are stored only as hashes and can be reset but never viewed.',
        ],
        'tasks' => [
            [
                'id'    => 'scan-gate',
                'title' => 'Scan at the gate',
                'who'   => 'Security guards',
                'steps' => [
                    'Open the Kiosk. If the device is not registered, enter a device name, the device type (guard station or student self-scan) and the assigned gate.',
                    'Sign in as the guard with your six-digit PIN.',
                    'Scan each student’s barcode with the scanner or camera. Use the Directory to look up a student without an ID. End Shift when you finish.',
                ],
            ],
            [
                'id'    => 'review-gate-logs',
                'title' => 'Review the logs',
                'who'   => 'Registrar, Administrators',
                'steps' => [
                    'Open Attendance Logs, pick the date, and filter by type (Time In or Time Out). Each row shows the student, barcode, scan time, gate, source, device and operator.',
                ],
            ],
            [
                'id'    => 'manage-devices',
                'title' => 'Manage devices and guard PINs',
                'who'   => 'Administrators',
                'steps' => [
                    'Open Kiosk Devices to see registered devices, their mode, gate and last seen. Revoke a device you no longer trust.',
                    'Set or reset a guard’s six-digit PIN, and review the recent kiosk access events: unlocks, locks, expiries and failed PINs.',
                ],
            ],
            [
                'id'    => 'parent-contacts',
                'title' => 'Manage parent contacts',
                'who'   => 'Registrar',
                'steps' => [
                    'Open Parent Contacts and choose Add Contact. Enter the name, email, mobile phone and linked students.',
                    'Choose how they are notified. SMS needs a mobile number. Parents using the mobile app register their device automatically.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A parent did not get a notification.', 'a' => 'Check that the contact has a mobile number for SMS or has registered in the mobile app, and that the student is linked to the contact.'],
        ],
        'related' => ['registrar'],
        'routes'  => ['student-attendance.*'],
        'page_tasks' => [
            'student-attendance.logs.index'    => 'review-gate-logs',
            'student-attendance.devices.index' => 'manage-devices',
            'student-attendance.parents.index' => 'parent-contacts',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'student-clearance',
        'title'    => 'Student clearance',
        'group'    => 'student',
        'icon'     => 'ClipboardDocumentCheckIcon',
        'summary'  => 'Year-end clearance: signatories clear each requirement, the adviser reviews, and the Registrar finalizes.',
        'keywords' => ['clearance', 'signatory', 'requirement', 'accountability', 'adviser review', 'finalize', 'clearance period', 'cleared', 'hold', 'waived', 'queue'],
        'access'   => ['permissions' => ['students.clearance.view', 'students.clearance.manage', 'students.clearance.sign', 'students.clearance.subject-sign', 'students.clearance.adviser-review', 'students.clearance.registrar', 'class-records.view'], 'roles' => ['Registrar']],
        'route'    => 'student-clearance.index',
        'audience' => ['Registrar', 'Advisers', 'Subject teachers', 'Nurse', 'Guidance', 'Librarian'],
        'overview' => [
            'A clearance period generates a clearance for each student. Each clearance has requirements signed off by their own signatories: laboratory, subject, administrative and a final group, plus intern-only items for dormers. Each signatory works from a queue. The adviser then reviews the whole clearance and the Registrar finalizes it.',
        ],
        'flow' => ['Registrar opens a period', 'Signatories clear requirements', 'Adviser reviews', 'Registrar finalizes'],
        'tasks' => [
            [
                'id'    => 'open-period',
                'title' => 'Open a clearance period',
                'who'   => 'Registrar',
                'steps' => [
                    'Open Student Clearance and choose Create Period.',
                    'Choose Generate / Sync Clearances to create or refresh each student’s clearance.',
                    'Under Requirement signatories assign each requirement to its user, or use the permission fallback, and mark which applies to whom.',
                ],
            ],
            [
                'id'    => 'sign-requirements',
                'title' => 'Clear requirements',
                'who'   => 'Signatories',
                'steps' => [
                    'Open Signatory Queue and filter by status: Pending, With accountability, Returned, Cleared, Waived or Not applicable.',
                    'For each item choose Clear, Hold (record the accountability) or Return, and add remarks.',
                ],
            ],
            [
                'id'    => 'adviser-review',
                'title' => 'Review and finalize',
                'who'   => 'Advisers, Registrar',
                'steps' => [
                    'The adviser opens the student’s clearance, checks progress and chooses Adviser Review.',
                    'The Registrar then chooses Finalize. Use PDF for a printable clearance, and Report or Export for the summary of cleared and pending students.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A student shows pending with nothing for me to sign.', 'a' => 'Open their clearance and check which requirement is open. The group, such as laboratory or subject, names the signatory to ask.'],
        ],
        'related' => ['registrar', 'residence-hall'],
        'routes'  => ['student-clearance.*'],
        'page_tasks' => [
            'student-clearance.index' => 'open-period',
            'student-clearance.queue' => 'sign-requirements',
            'student-clearance.show'  => 'adviser-review',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'health-services',
        'title'    => 'Health services',
        'group'    => 'student',
        'icon'     => 'HeartIcon',
        'summary'  => 'Clinic consultations for students and employees, a walk-in kiosk, physician schedules and student medical records.',
        'keywords' => ['health', 'clinic', 'consultation', 'nurse', 'vitals', 'kiosk', 'walk-in', 'physician', 'schedule', 'medical record', 'disposition', 'statistics', 'logs'],
        'access'   => ['roles' => ['Nurse', 'Clinic'], 'permissions' => ['health.view', 'health.manage', 'students.health.view']],
        'route'    => 'consultations.index',
        'audience' => ['Nurse', 'Students and employees (patients)'],
        'overview' => [
            'Clinic visits are logged as consultations. A patient can be a student or an employee, and a visit is either walk-in or scheduled with the physician. The nurse records vitals, the action taken, medicine given and the disposition, and prints the record when needed.',
        ],
        'tasks' => [
            [
                'id'    => 'record-consultation',
                'title' => 'Record a consultation',
                'who'   => 'Nurse',
                'steps' => [
                    'Open Consultations and choose New Appointment. Pick the patient type, the walk-in or scheduled type, and the schedule when scheduled.',
                    'Tick the concerns: not feeling well, stomachache, headache, toothache, injury or others.',
                    'Open the consultation, choose Record Vitals (temperature, pulse rate, oxygen, blood pressure), and record the action taken, medicine given, time out and disposition.',
                    'Print the record. Edit Vitals corrects them.',
                ],
            ],
            [
                'id'    => 'clinic-kiosk',
                'title' => 'Use the clinic kiosk',
                'who'   => 'Students',
                'steps' => [
                    'At the Clinic Kiosk choose Walk-in Consultation or Scheduled Consultation and enter the PISAY ID.',
                    'Choose the schedule if scheduled, tick the concerns, and Submit.',
                ],
            ],
            [
                'id'    => 'clinic-admin',
                'title' => 'Schedules, logs and statistics',
                'who'   => 'Nurse',
                'steps' => [
                    'Doctor’s Schedule sets the physician’s available times.',
                    'Consultation Logs prints the log, Statistics Report summarizes visits, and Student Medical Records holds each student’s medical record.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['guidance-services', 'registrar'],
        'routes'  => ['consultations.*', 'health', 'health.*', 'physician-schedule.*', 'students.health.*'],
        'page_tasks' => [
            'consultations.index'      => 'record-consultation',
            'physician-schedule.index' => 'clinic-admin',
            'students.health.index'    => 'clinic-admin',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'guidance-services',
        'title'    => 'Guidance services',
        'group'    => 'student',
        'icon'     => 'LifebuoyIcon',
        'summary'  => 'Refer a student to Guidance, log consultations and counseling session reports, and keep cumulative records.',
        'keywords' => ['guidance', 'referral', 'counseling', 'session report', 'cs', 'cumulative record', 'egcu', 'adviser', 'psychologist', 'follow-up', 'intervention', 'kiosk'],
        'access'   => ['permissions' => ['guidance.view', 'guidance.refer', 'guidance.manage', 'guidance.cumulative.view', 'guidance.cumulative.manage']],
        'route'    => 'guidance.dashboard',
        'audience' => ['Teachers and advisers (refer)', 'Guidance counselors'],
        'overview' => [
            'Anyone with the referral permission can refer a student. The Guidance Office receives the referral, assigns a counselor and a schedule, records the intervention, and files a counseling session report. The Elementary-to-Grade 12 cumulative record, EGCU, keeps each student’s guidance profile.',
        ],
        'tasks' => [
            [
                'id'    => 'refer-student',
                'title' => 'Refer a student',
                'who'   => 'Teachers, advisers',
                'steps' => [
                    'Open Refer to Guidance. Search for the student.',
                    'Pick the referral category, describe the concern and choose the behavior spotted.',
                    'Choose Refer to Guidance. You get a reference number. Track it under My Referrals.',
                ],
            ],
            [
                'id'    => 'handle-referral',
                'title' => 'Handle a referral',
                'who'   => 'Guidance counselors',
                'steps' => [
                    'Open Consultations. Open a referral to set the assigned date and time and the class adviser involved.',
                    'Record the intervention details and set the status: For Follow-up, For Monitoring, Done Intervention, or Refer to School Psychologist. Set a follow-up date where needed.',
                ],
            ],
            [
                'id'    => 'session-report',
                'title' => 'File a counseling session report',
                'who'   => 'Guidance counselors',
                'steps' => [
                    'Open Session Reports and choose + New Session Report.',
                    'Complete the client profile, strategies used, concern, difficulties presented and counselor’s notes. At least one strategy is required.',
                    'Save, then Print the CS form.',
                ],
            ],
            [
                'id'    => 'cumulative-records',
                'title' => 'Open cumulative records',
                'who'   => 'Guidance counselors',
                'steps' => [
                    'Open Cumulative Records, filter by status, and search by name, ID or LRN. Choose View on a student to open their profile.',
                    'Transaction Reports summarizes guidance transactions, and Session Reports holds the counseling forms.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['health-services', 'student-discipline'],
        'routes'  => ['guidance.*'],
        'page_tasks' => [
            'guidance.refer'                 => 'refer-student',
            'guidance.my-referrals'          => 'refer-student',
            'guidance.consultations.index'   => 'handle-referral',
            'guidance.session-reports.index' => 'session-report',
            'guidance.cumulative.index'      => 'cumulative-records',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'student-discipline',
        'title'    => 'Student discipline',
        'group'    => 'student',
        'icon'     => 'ScaleIcon',
        'summary'  => 'File an anecdotal report, and let the Discipline Office receive, classify and resolve the case.',
        'keywords' => ['discipline', 'anecdotal report', 'offense', 'level 1', 'level 2', 'level 3', 'bullying', 'case', 'sanction', 'confiscated', 'intervention', 'sdo', 'cancel', 'reopen', 'remark'],
        'access'   => ['permissions' => ['discipline.file', 'discipline.view', 'discipline.manage']],
        'route'    => 'discipline.cases.index',
        'audience' => ['Teachers (file)', 'Discipline Office'],
        'overview' => [
            'A case starts as an anecdotal report filed against a student. The Discipline Office receives it with a signed acknowledgment, reviews and classifies it by offense, level and threat level, records interventions and sanctions, and resolves or dismisses it. A bullying report is flagged and has a faster response time.',
        ],
        'flow' => ['Report filed', 'Received and signed', 'Reviewed and classified', 'Interventions', 'Resolved or dismissed'],
        'tasks' => [
            [
                'id'    => 'file-report',
                'title' => 'File a report',
                'who'   => 'Teachers',
                'steps' => [
                    'Open Student Discipline and choose File a Report.',
                    'Search the student, then pick the offense from the catalog and its level, or describe the nature of the offense if it is not listed.',
                    'Enter the date, time and place, other witnesses and the narrative. Attach photos or files, tick the bullying box if it applies, and note the interventions done.',
                    'Choose File Anecdotal Report.',
                ],
            ],
            [
                'id'    => 'process-case',
                'title' => 'Process a case',
                'who'   => 'Discipline Office',
                'steps' => [
                    'Open Cases, filter by status or level, and open a case. Choose Mark Received and sign with your PIN as the receiving officer.',
                    'Choose Review / Classify to set the offense, level, threat level and remarks.',
                    'Use Add Intervention to record warnings, counseling and other actions. Add captions to the attachments.',
                    'Choose Resolve / Dismiss with the outcome, sanction and notes. Your PIN digitally signs the resolution. Print produces the case PDF.',
                    'Choose Cancel to stop a case, giving a reason; a closed case can be reopened with a reason. Add a Remark at any status, and tick Visible to filer if the teacher who filed it should see it.',
                ],
                'tip' => 'Cancelled and dismissed cases are left out of the student’s Character Rating data.',
            ],
            [
                'id'    => 'discipline-catalog',
                'title' => 'Maintain the offense catalog and confiscated items',
                'who'   => 'Discipline Office',
                'steps' => [
                    'Offense Catalog holds the offenses and their levels. Confiscated Items tracks items taken from students until they are returned.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['guidance-services'],
        'routes'  => ['discipline.*'],
        'page_tasks' => [
            'discipline.cases.create'     => 'file-report',
            'discipline.cases.index'      => 'process-case',
            'discipline.cases.show'       => 'process-case',
            'discipline.offenses.index'   => 'discipline-catalog',
            'discipline.confiscated.index' => 'discipline-catalog',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'residence-hall',
        'title'    => 'Residence hall',
        'group'    => 'student',
        'icon'     => 'HomeModernIcon',
        'summary'  => 'Dormer applications, rooms and beds, leave passes, housekeeping, incidents and monthly fees.',
        'keywords' => ['residence hall', 'dormitory', 'dorm', 'dormer', 'application', 'brh', 'grh', 'room', 'bed', 'leave pass', 'housekeeping', 'incident', 'fees', 'lodging', 'check-in'],
        'access'   => ['permissions' => ['rh.dashboard.view', 'rh.applications.view', 'rh.interns.view', 'rh.leave-passes.view', 'rh.housekeeping.manage', 'rh.incidents.manage', 'rh.fees.manage', 'rh.rooms.manage']],
        'route'    => 'rh.dashboard',
        'audience' => ['Dorm manager', 'Dormers', 'Guards'],
        'overview' => [
            'The residence hall module follows the campus RHU forms. Students apply for accommodation, the application is evaluated and approved, and the student is enrolled as a dormer in a room and bed. Dormers file leave passes for time away, which are approved and logged out and in at the gate. The hall also tracks housekeeping, incidents and monthly lodging fees.',
        ],
        'tasks' => [
            [
                'id'    => 'rh-application',
                'title' => 'Process an application',
                'who'   => 'Dorm manager',
                'steps' => [
                    'Open Applications and choose New Application to record one, or Review an application submitted from the Student Portal.',
                    'Enter or check the grade level, preferred hall (BRH for boys or GRH for girls), home province, distance, scholarship category and foster parent information.',
                    'Evaluate it, then Approve, Reject or Waitlist it.',
                ],
            ],
            [
                'id'    => 'rh-enroll',
                'title' => 'Enroll a dormer',
                'who'   => 'Dorm manager',
                'steps' => [
                    'Open Dormers and choose Enroll Dormer. Pick the student, the room and bed, the monthly lodging fee, the check-in date and the contract dates.',
                    'The roster shows each dormer’s status: Active, Suspended, Checked Out or Terminated.',
                ],
            ],
            [
                'id'    => 'rh-leave-pass',
                'title' => 'Leave passes',
                'steps' => [
                    'A dormer or the dorm manager chooses New Pass, enters the dormer ID, the purpose (Go Home, School Activity or Other), the destination, expected return and any companion.',
                    'The dorm manager chooses Approve or Reject. The guard then uses Log Out and, on return, Log In.',
                ],
            ],
            [
                'id'    => 'rh-fees',
                'title' => 'Bill and collect fees',
                'who'   => 'Dorm manager',
                'steps' => [
                    'Open Fee Ledger and choose Generate Month to create fee records for all active dormers, then Mark Paid when payment is received.',
                    'Rooms, Housekeeping and Incidents keep the hall’s other records.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['student-clearance'],
        'routes'  => ['rh.*'],
        'page_tasks' => [
            'rh.applications.index' => 'rh-application',
            'rh.interns.index'      => 'rh-enroll',
            'rh.leave-passes.index' => 'rh-leave-pass',
            'rh.fees.index'         => 'rh-fees',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'library',
        'title'    => 'Library services',
        'group'    => 'student',
        'icon'     => 'BookOpenIcon',
        'summary'  => 'Manage the collection catalog, process borrowing and returns, and track library visits.',
        'keywords' => ['library', 'collection', 'borrow', 'return', 'overdue', 'accession', 'call number', 'isbn', 'category', 'attendance', 'due date', 'borrower history'],
        'access'   => ['roles' => ['Librarian'], 'permissions' => ['library.manage', 'library.view']],
        'route'    => 'library.borrowings.index',
        'audience' => ['Librarian'],
        'overview' => [
            'The library keeps a catalog of collections (instructional materials, books, periodicals, non-print and theses) with accession and call numbers. Borrowers are students or employees. The attendance page is a log of scanned library visits.',
        ],
        'tasks' => [
            [
                'id'    => 'add-collection',
                'title' => 'Add to the catalog',
                'steps' => [
                    'Open Collections and choose New Collection. Enter the accession and call numbers, author, title, type, edition, publisher, year, ISBN, subject and category.',
                    'Collection Categories maintains the category list.',
                ],
            ],
            [
                'id'    => 'borrow-return',
                'title' => 'Borrow and return',
                'steps' => [
                    'Open Borrowing and choose New Borrowing. Enter the collection ID, pick Student or Employee and the borrower, and add remarks. Choose Process Borrow.',
                    'To return an item, use the return action on its row. Overdue items are marked. Override due date extends a loan, and the history shows a borrower’s or a collection’s record.',
                ],
            ],
            [
                'id'    => 'library-visits',
                'title' => 'Check visits and statistics',
                'steps' => [
                    'Library Attendance lists each scan with the PISAY ID, name and time, and can be searched. Statistics Report summarizes library use.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['student-clearance'],
        'routes'  => ['library.*'],
        'page_tasks' => [
            'library.collections.index' => 'add-collection',
            'library.borrowings.index'  => 'borrow-return',
            'library.attendance.index'  => 'library-visits',
        ],
        'updated' => '2026-10-24',
    ],
];
