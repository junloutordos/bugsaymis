<?php

/** Performance & development. */
return [
    [
        'slug'     => 'ipcr',
        'title'    => 'IPCR (individual performance)',
        'group'    => 'perf',
        'icon'     => 'ClipboardDocumentListIcon',
        'summary'  => 'Set your targets, record accomplishments, and move your IPCR through rating and review.',
        'keywords' => ['ipcr', 'ipcr v2', 'targets', 'accomplishment', 'rating', 'strategic', 'core', 'support', 'function', 'pmt', 'director sign', 'rating period', 'semester', 'spms', 'division chief', 'auh', 'acidaa'],
        'access'   => ['permissions' => ['ipcr.view', 'ipcr.v2.view', 'ipcr.approve', 'ipcr.v2.approve', 'ipcr.monitor', 'ipcr.v2.monitor', 'ipcr.admin']],
        'route'    => 'employee-ipcr-v2.index',
        'audience' => ['All employees', 'Academic unit heads', 'Division chiefs', 'PMT', 'HR', 'Campus Director'],
        'overview' => [
            'The Individual Performance Commitment and Review is your performance record for a rating period. A fiscal year has two semestral rating periods. IPCR V2 is built on three functions that carry percentage weights set per division, by default Strategic 30, Core 50 and Support 20. Strategic items mirror the campus OPCR, so everyone in the campus shares them. Core items come from your own functions, which for faculty are generated from your teaching loads. Support items are your other tasks.',
            'IPCR (the original version) and IPCR V2 both appear in the menu. Use the version your office tells you is current for the rating period.',
        ],
        'flow' => ['Generate and set targets', 'Supervisor approves targets', 'You record accomplishments', 'Supervisor rates', 'PMT reviews', 'Campus Director signs'],
        'tasks' => [
            [
                'id'    => 'set-targets',
                'title' => 'Generate and submit your targets',
                'who'   => 'Employees',
                'steps' => [
                    'Open IPCR V2 and choose Generate Targets for the current rating period. If a record exists, use View Existing Record.',
                    'Open the record. If your functions changed, use Sync from Employee Functions to refresh the Core rows before you submit.',
                    'Check each function’s target and success indicator, then choose Submit for Review. Your supervisor reviews the targets next.',
                ],
                'tip' => 'Targets are copied into the record when you generate it. Changing your functions later does not change a record already generated, so sync first.',
            ],
            [
                'id'    => 'record-accomplishments',
                'title' => 'Record accomplishments and submit for rating',
                'who'   => 'Employees',
                'steps' => [
                    'Once targets are approved, fill in the actual accomplishment against each target.',
                    'Choose Submit for Rating. After submission the form is locked, so review carefully.',
                    'Use Print PDF to get the document.',
                ],
            ],
            [
                'id'    => 'rate-subordinate',
                'title' => 'Review and rate a team member',
                'who'   => 'Supervisors',
                'steps' => [
                    'Open My Division (or My Unit for academic unit heads) and choose the record.',
                    'At target stage, choose Approve Targets, or Return for Revision with remarks.',
                    'At rating stage, enter the ratings and remarks and choose Submit to PMT.',
                ],
            ],
            [
                'id'    => 'pmt-review',
                'title' => 'PMT review and director signature',
                'who'   => 'PMT, Campus Director',
                'steps' => [
                    'Open PMT Review and choose a record.',
                    'Choose Approve or Return. The Campus Director uses Director Sign to finalize.',
                ],
            ],
            [
                'id'    => 'ipcr-versions',
                'title' => 'Where each version and review page is',
                'steps' => [
                    'IPCR V2 is your own record. My Unit is the Academic Unit Head’s review list, My Division (V2) is the Division Chief’s review list, HR IPCR V2 Review is HR’s read-only monitor and PMT Review (V2) is the PMT’s list.',
                    'IPCR V2 Monitoring (All Stages) lets administrators follow any record at any stage. The original IPCR (V1) is kept for records already in it, but its menu entries are hidden; use IPCR V2 for the current rating period.',
                ],
            ],
            [
                'id'    => 'ipcr-periods',
                'title' => 'Manage rating periods',
                'who'   => 'HR, Administrators',
                'steps' => [
                    'Open Rating Periods and choose Add Fiscal Year. Two semestral periods are created, both open.',
                    'Use Set Current for the period in use, Close when it ends and Reopen if you must. Copy Framework carries the performance framework from a previous fiscal year.',
                    'HR IPCR Review and Monitoring pages let HR and administrators follow every record across all stages.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I can’t edit my IPCR.', 'a' => 'Records are editable only in the early stages, such as New Target or Returned for Revision. After you submit, it is locked for your supervisor.'],
            ['q' => 'Who rates me?', 'a' => 'Staff are rated by their Division Chief, then reviewed by the PMT and signed by the Campus Director. Faculty follow the academic chain through their Academic Unit Head. The record shows the chain.'],
        ],
        'related' => ['opcr-and-strategic-plan', 'committees-and-assignments'],
        'routes' => ['employee-ipcr-v2.*', 'my-unit-ipcr-v2.*', 'division-chief-ipcr-v2.*', 'hr-ipcr-v2.*', 'pmt-ipcr-v2.*', 'admin-ipcr-v2.*', 'ipcr-rating-periods.*', 'employee-ipcr.*'],
        'page_tasks' => [
            'employee-ipcr-v2.index' => 'set-targets',
            'my-unit-ipcr-v2.index' => 'rate-subordinate',
            'division-chief-ipcr-v2.index' => 'rate-subordinate',
            'pmt-ipcr-v2.index' => 'pmt-review',
            'ipcr-rating-periods.index' => 'ipcr-periods',
        ],
        'tours' => [
            [
                'id'      => 'ipcr',
                'title'   => 'Tour: My IPCR V2',
                'summary' => 'Get started with your IPCR V2 record.',
                'routes'  => ['employee-ipcr-v2.index'],
                'steps'   => [
                    ['target' => null, 'title' => 'My IPCR V2', 'body' => 'Your Individual Performance Commitment and Review for each rating period, built on Strategic, Core and Support functions.'],
                    ['target' => 'ipcr-period', 'title' => 'Rating period', 'body' => 'Pick the rating period here, then Generate Targets to start a new record, or View Existing Record to open one you already made.'],
                    ['target' => 'ipcr-search', 'title' => 'Find a record', 'body' => 'Search your records by rating period or status.'],
                    ['target' => 'ipcr-status', 'title' => 'Status', 'body' => 'The badge tracks the record through target review, rating, PMT review and the Campus Director’s signature.'],
                    ['target' => 'ipcr-rating', 'title' => 'Final rating', 'body' => 'The final numeric rating appears here once the record is rated and signed.'],
                ],
            ],
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'opcr-and-strategic-plan',
        'title'    => 'OPCR, strategic plan and work distribution',
        'group'    => 'perf',
        'icon'     => 'PresentationChartLineIcon',
        'summary'  => 'The campus-level performance commitments, the DOST strategic plan behind them, and the work distribution plan.',
        'keywords' => ['opcr', 'dost strategic plan', 'pillar', 'strategy', 'sub-strategy', 'agency outcome', 'performance indicator', 'wdp', 'work distribution plan', 'fiscal year', 'clone', 'signatories'],
        'access'   => ['permissions' => ['ipcr.view', 'opcr.view', 'opcr.manage']],
        'route'    => 'opcr.index',
        'audience' => ['Campus Director', 'PMT', 'HR', 'Division chiefs'],
        'overview' => [
            'The OPCR lists the campus’s performance indicators for each fiscal year, with targets, budget, accountable divisions, accomplishments and ratings. Strategic items in everyone’s IPCR come from it. The DOST Strategic Plan breaks outcomes into pillars, strategies and sub-strategies, which the OPCR indicators attach to. The Work Distribution Plan says who is rated on which indicator and from what source of work.',
        ],
        'tasks' => [
            [
                'id'    => 'opcr-indicators',
                'title' => 'Maintain OPCR indicators',
                'who'   => 'PMT, Campus Director',
                'steps' => [
                    'Open OPCR and choose the fiscal year.',
                    'Edit an indicator to set the PSHS program, the description, the target, the budget and the divisions accountable. Record the accomplishment and rating (Q/E/T/A) as the year progresses.',
                    'Use Clone from FY to start a new year from a previous one, and Edit Signatories to set the names printed on the OPCR. Export PDF produces the document.',
                ],
            ],
            [
                'id'    => 'strategic-plan',
                'title' => 'Maintain the DOST strategic plan',
                'who'   => 'PMT',
                'steps' => [
                    'Open DOST Strategic Plan and choose New Pillar. Enter the outcome statement and tag the PSHS programs it covers.',
                    'Under a pillar add strategies, and under a strategy add sub-strategies. New Full Entry creates the whole chain in one go.',
                    'Items shown as Unlinked are not yet attached to anything.',
                ],
            ],
            [
                'id'    => 'agency-outcomes',
                'title' => 'Agency organizational outcomes and performance indicators',
                'who'   => 'PMT',
                'steps' => [
                    'Agency Org Outcome lists the agency-level outcomes that the strategic plan and the OPCR align to.',
                    'Performance Indicators holds the indicators that work distribution plans and OPCR items refer to.',
                ],
            ],
            [
                'id'    => 'wdp',
                'title' => 'Maintain the work distribution plan',
                'who'   => 'PMT, HR',
                'steps' => [
                    'Open Work Distribution Plan and choose New WDP.',
                    'Select the performance indicator, enter the success indicator, the offices, committees or special assignments involved, and who rates it.',
                    'Pick the load source for faculty frameworks, such as teaching load, research load or committee work. Filter by fiscal year to see one year’s plans.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'Employees see a different Strategic section from last period.', 'a' => 'Strategic items reflect the current OPCR live. If indicators changed mid-period, everyone’s Strategic section changes with them.'],
        ],
        'related' => ['ipcr', 'committees-and-assignments'],
        'routes' => ['opcr.*', 'dost-strategic-plan.*', 'outcome.*', 'performanceindicator.*', 'workdistribution.*'],
        'page_tasks' => [
            'opcr.index' => 'opcr-indicators',
            'dost-strategic-plan.index' => 'strategic-plan',
            'outcome.index' => 'agency-outcomes',
            'performanceindicator.index' => 'agency-outcomes',
            'workdistribution.index' => 'wdp',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'committees-and-assignments',
        'title'    => 'Committees, assignments and accomplishments',
        'group'    => 'perf',
        'icon'     => 'UserGroupIcon',
        'summary'  => 'Committee membership with task boards, special assignments, and your own accomplishment log.',
        'keywords' => ['committee', 'chairperson', 'task board', 'special assignment', 'roster', 'sub-committee', 'accomplishment', 'mov', 'load units', 'rate member', 'office order'],
        'access'   => ['permissions' => ['accomplishments.view', 'faculty_loading.manage']],
        'route'    => 'pm-committees.my',
        'audience' => ['Committee members', 'Chairpersons', 'Employees'],
        'overview' => [
            'A committee has a chairperson and members with roles such as Member, Secretary or Co-Chairperson. Committees are tagged to work distribution plans, and the chairperson rates each member’s accomplishments, which feed the member’s IPCR. A special assignment is a similar group led by a coordinator. My Accomplishments is a personal log you can attach to your IPCR.',
        ],
        'tasks' => [
            [
                'id'    => 'work-committee',
                'title' => 'Work in a committee',
                'who'   => 'Members',
                'steps' => [
                    'Open My Committees and choose a committee, then its task board.',
                    'Move tasks across the status columns as work progresses, and submit your accomplishment with a link to your means of verification.',
                ],
            ],
            [
                'id'    => 'rate-members',
                'title' => 'Rate members',
                'who'   => 'Chairpersons',
                'steps' => [
                    'Open the committee and find the member under Members.',
                    'Choose Rate. You can use the latest accomplishment submitted on the board, then enter the rating on the scale shown.',
                    'A member whose IPCR targets are not yet approved cannot be rated; the page says Targets not yet approved.',
                ],
            ],
            [
                'id'    => 'manage-committee',
                'title' => 'Create and amend committees',
                'who'   => 'HR, CID Chief',
                'steps' => [
                    'Open Committees and choose New Committee. Enter the lifecycle (Perpetual, School Year, Seasonal or Special/Office Order), the head, the order or issuance number and the members with their roles and load units. Add sub-committees for a main committee.',
                    'Use Amend to replace a committee, Revoke to end it, and Export Roster for the current term’s active roster as PDF or Excel.',
                    'Special Assignments, under Data Management, holds assignments and their coordinators in the same way.',
                ],
            ],
            [
                'id'    => 'my-accomplishments',
                'title' => 'Keep your accomplishment log',
                'who'   => 'Employees',
                'steps' => [
                    'Open My Accomplishments and choose Add Accomplishment.',
                    'Filter by month to review what you logged.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['ipcr', 'opcr-and-strategic-plan'],
        'routes' => ['pm-committees.*', 'pm-special-assignments.*', 'my-accomplishments.*'],
        'page_tasks' => [
            'pm-committees.my' => 'work-committee',
            'pm-committees.index' => 'manage-committee',
            'pm-special-assignments.index' => 'manage-committee',
            'my-accomplishments.index' => 'my-accomplishments',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'learning-and-development',
        'title'    => 'Learning and development',
        'group'    => 'perf',
        'icon'     => 'AcademicCapIcon',
        'summary'  => 'Training needs, learning programs and sessions, your training history, and your individual development plan.',
        'keywords' => ['training', 'tna', 'training needs', 'learning program', 'session', 'idp', 'development plan', 'evaluation', 'certificate', 'competency'],
        'access'   => ['permissions' => ['lnd.view']],
        'route'    => 'lnd.my-trainings',
        'audience' => ['All employees', 'HR'],
        'overview' => [
            'HR plans learning programs (Mandatory, Technical, Leadership or Functional) and schedules sessions for them. You can see the trainings you took, the evaluations and certificates, and your development plan. The training needs analysis records competency gaps and recommended training for each employee.',
        ],
        'tasks' => [
            [
                'id'    => 'my-training-history',
                'title' => 'See your trainings and evaluate them',
                'who'   => 'Employees',
                'steps' => [
                    'Open My Trainings to see each program, session date, provider, your attendance and completion, and the certificate.',
                    'Choose + Evaluate on a completed training to submit your evaluation.',
                ],
            ],
            [
                'id'    => 'my-idp',
                'title' => 'Follow your IDP',
                'who'   => 'Employees',
                'steps' => [
                    'Open My IDP to see your development activities by year, with the learning program, supervisor and timeline. Choose View Details for one activity.',
                ],
            ],
            [
                'id'    => 'manage-training',
                'title' => 'Plan programs and sessions',
                'who'   => 'HR',
                'steps' => [
                    'Open Learning Programs and choose New Program. Enter the type, competency area, target position, provider, dates, hours and budget.',
                    'Open Training Sessions and choose New Session. Pick the program, set the date and time, venue, mode (Face-to-Face, Online or Blended), facilitator and maximum participants.',
                    'Use Complete on a session when it ends so attendance and certificates are recorded.',
                ],
            ],
            [
                'id'    => 'manage-tna',
                'title' => 'Record training needs',
                'who'   => 'HR, supervisors',
                'steps' => [
                    'Open Training Needs (TNA) and choose Add Need. Pick the employee, competency area, the gap, current and target levels, and the recommended training.',
                    'Approve a need, or Defer it with remarks. Consolidation View groups needs for planning.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['ipcr', 'rewards-and-recognition'],
        'routes' => ['lnd.*'],
        'page_tasks' => [
            'lnd.my-trainings' => 'my-training-history',
            'lnd.my-idp' => 'my-idp',
            'lnd.programs.index' => 'manage-training',
            'lnd.sessions.index' => 'manage-training',
            'lnd.tna.index' => 'manage-tna',
        ],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'rewards-and-recognition',
        'title'    => 'Rewards and recognition (PRAISE)',
        'group'    => 'perf',
        'icon'     => 'TrophyIcon',
        'summary'  => 'Nominate colleagues for awards, evaluate nominations, and issue Gantimpala Agad spot recognition.',
        'keywords' => ['praise', 'award', 'nomination', 'evaluation', 'committee', 'gantimpala agad', 'form 4', 'appeal', 'recognition', 'criteria', 'kiosk', 'incentive'],
        'access'   => ['permissions' => ['rewards.view', 'rewards.gantimpala.view']],
        'route'    => 'rewards.dashboard',
        'audience' => ['All employees', 'PRAISE committee', 'Campus Director', 'HR'],
        'overview' => [
            'The Program on Awards and Incentives for Service Excellence (PRAISE) follows the campus QMS manual. An employee or unit is nominated for an award type. The nomination is screened, evaluated by the committee against the award’s criteria, decided by the chairperson, and where the award is system-level, forwarded for system review. Declined nominees can appeal.',
            'Gantimpala Agad is the quick route for instant recognition of a commendable act, using the printed PRAISE Form 4 fields, with an in-app form and a public kiosk.',
        ],
        'flow' => ['Nomination', 'Screening', 'Committee evaluation', 'Chairperson decision', 'System-level review (if applicable)'],
        'tasks' => [
            [
                'id'    => 'nominate',
                'title' => 'Nominate someone',
                'who'   => 'Employees',
                'steps' => [
                    'Open Nominations and choose New Nomination, or + Nominate Someone from My Recognitions. My PRAISE Surveys lists any award surveys you are asked to answer.',
                    'Select the award and the nominee. For unit awards, add the unit or office members. Set the period, such as CY 2026.',
                    'Attach supporting documents (PDF, Word, JPG or PNG, up to 5 MB each) and answer the eligibility checks: no pending administrative or criminal case, and no unliquidated cash advances.',
                    'Submit Nomination. Follow it from Nominations and My Recognitions.',
                ],
            ],
            [
                'id'    => 'evaluate-nominations',
                'title' => 'Evaluate nominations',
                'who'   => 'PRAISE committee',
                'steps' => [
                    'Open Evaluation Panel to see nominations awaiting evaluation.',
                    'Score each criterion, add remarks if you want, and choose Submit My Scores.',
                ],
            ],
            [
                'id'    => 'decide-nominations',
                'title' => 'Decide on nominations',
                'who'   => 'Chairperson',
                'steps' => [
                    'Open Approvals to see nominations awaiting the chairperson’s decision.',
                    'Choose Approve or Reject, with remarks. System-Level Review and Appeals cover nominations forwarded to the system level and appeals against decisions.',
                ],
            ],
            [
                'id'    => 'gantimpala',
                'title' => 'Give a Gantimpala Agad nomination',
                'steps' => [
                    'Open Gantimpala Agad and choose + Nominate (In-App). Search for the employee, or type a unit or office name.',
                    'Describe who is commending, the commendable action, the activity or service, the date and the venue.',
                    'Certify the information. Your digital signature on file is applied, so set one up in your profile first.',
                    'Status moves through Pending, Under Review, Endorsed and Approved, or Rejected. Open Public Kiosk opens the walk-up form for people without an account.',
                ],
            ],
            [
                'id'    => 'manage-awards',
                'title' => 'Manage award types and the committee',
                'who'   => 'HR, Administrators',
                'steps' => [
                    'Award Types maintains the awards and their criteria.',
                    'PRAISE Committee lists the committee seats. Choose Add Member, pick the employee, the seat, the level (Campus or System), the role (Chairperson, Secretariat or Member) and the dates.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I cannot submit a nomination.', 'a' => 'Both eligibility checks must be true: no pending administrative or criminal case and no unliquidated cash advances. Check the nominee, and attach the supporting document.'],
        ],
        'related' => ['learning-and-development', 'hr-dashboard'],
        'routes' => ['rewards.*'],
        'page_tasks' => [
            'rewards.nominations.index' => 'nominate',
            'rewards.evaluations.panel' => 'evaluate-nominations',
            'rewards.approvals.index' => 'decide-nominations',
            'rewards.gantimpala.index' => 'gantimpala',
            'rewards.types.index' => 'manage-awards',
            'rewards.committee.index' => 'manage-awards',
        ],
        'updated' => '2026-10-24',
    ],
];
