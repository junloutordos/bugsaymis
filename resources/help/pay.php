<?php

/** Payroll & compliance. */
return [
    [
        'slug'     => 'payroll',
        'title'    => 'Payroll and payslips',
        'group'    => 'pay',
        'icon'     => 'BanknotesIcon',
        'summary'  => 'Run semi-monthly payroll, release it, upload cashier disbursements, and read your own payslips.',
        'keywords' => ['payroll', 'payslip', 'salary', 'net pay', 'deductions', 'gsis', 'philhealth', 'pag-ibig', 'withholding tax', 'cashier', 'disbursement', 'register', 'atm credit'],
        'access'   => ['permissions' => ['payroll.view', 'payroll.manage', 'payroll.upload', 'payroll.view_all'], 'roles' => ['Faculty', 'Staff']],
        'route'    => 'payroll.my-payslips.index',
        'audience' => ['All employees (own payslips)', 'Payroll officers', 'Cashier'],
        'overview' => [
            'Payroll is computed semi-monthly from the salary schedule and each employee’s DTR: basic pay for the half month, days worked and absent, lates and undertime, allowances, withholding tax and the other deductions. Each run has a control number and moves from creation through processing and approval to release.',
            'Cashier disbursement batches are handled separately under Payroll Upload.',
        ],
        'flow' => ['Create run', 'Process', 'Approve', 'Release', 'Payslips available'],
        'tasks' => [
            [
                'id'    => 'my-payslips',
                'title' => 'View your payslips',
                'who'   => 'Employees',
                'steps' => [
                    'Open Payroll, then My Payslips. Each line shows the basic salary and net pay, and notes when a bonus or SALA is included.',
                    'Choose View to read the payslip, or PDF to download it. It lists earnings, deductions, net pay and the amount due for the half.',
                ],
            ],
            [
                'id'    => 'create-run',
                'title' => 'Create and process a payroll run',
                'who'   => 'Payroll officers',
                'steps' => [
                    'Open Payroll Runs and choose New Payroll Run.',
                    'Pick the year, month and period: 1st Half (1 to 15) or 2nd Half (16 to end of month). Setting a pay date is optional.',
                    'Open the run and choose Process to compute every employee’s pay.',
                    'Review the employee records. Open one to see the breakdown: days worked and absent, lates, undertime, absence and tardiness deductions, allowances and withholding tax.',
                ],
            ],
            [
                'id'    => 'approve-release',
                'title' => 'Approve and release',
                'who'   => 'Payroll officers',
                'steps' => [
                    'Check the totals for gross pay, deductions and net pay.',
                    'Choose Approve, add remarks if you like, and Confirm Approval.',
                    'Choose Release to publish the payslips to employees.',
                    'Use Reports for the Payroll Register, the Deductions Register and all payslips as a ZIP. Cancel Run withdraws a run that should not proceed.',
                ],
            ],
            [
                'id'    => 'allowance-types',
                'title' => 'Maintain allowance types',
                'who'   => 'Payroll officers',
                'steps' => [
                    'Open Allowance Types to add or edit the allowances that payroll can include, such as those that appear under Allowances on an employee’s breakdown.',
                ],
            ],
            [
                'id'    => 'cashier-upload',
                'title' => 'Upload a cashier disbursement',
                'who'   => 'Cashier',
                'steps' => [
                    'Open Payroll Upload and choose Upload Payroll.',
                    'Select the disbursement type or types that apply, then download the CSV template. It already lists every Plantilla employee with their Employee No.; rows are matched by that number, so keep it unchanged and fill in the amounts.',
                    'Enter the period and ATM credit dates. The 2nd half credit date can be left blank and set later from the Preview page.',
                    'Upload the CSV, check the Preview, then confirm. For an accumulated release, use Add Another Month to add a separate batch.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'My payslip shows deductions for lates I think are wrong.', 'a' => 'Payroll uses your DTR. Check the DTR for those dates, ask HR to correct it, and Payroll will recompute on the next run.'],
        ],
        'routes' => ['payroll.*'],
        'page_tasks' => [
            'payroll.my-payslips.index' => 'my-payslips',
            'payroll.create'            => 'create-run',
            'payroll.allowances.index'  => 'allowance-types',
            'payroll.cashier.index'     => 'cashier-upload',
        ],
        'tours' => [
            [
                'id'      => 'payroll',
                'title'   => 'Tour: My Payslips',
                'summary' => 'Read, open and download your payslips.',
                'routes'  => ['payroll.my-payslips.index'],
                'steps'   => [
                    ['target' => null, 'title' => 'My Payslips', 'body' => 'This is your payslip history from PSHS-CRC. A payslip appears here once its payroll run is released.'],
                    ['target' => 'payslip-list', 'title' => 'Each pay period', 'body' => 'Every card is one half-month. It shows your Basic Salary and Net Pay, with a Bonus/SALA included badge when a bonus or SALA was added.'],
                    ['target' => null, 'title' => 'View or download', 'body' => 'On a card, choose View to read the full breakdown of earnings, deductions and net pay, or PDF to download the payslip.'],
                    ['target' => 'payslip-pages', 'title' => 'Older payslips', 'body' => 'Use the pager to move through earlier pay periods.'],
                ],
            ],
        ],
        'related' => ['daily-time-record', 'lates-and-undertime'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'saln',
        'title'    => 'SALN',
        'group'    => 'pay',
        'icon'     => 'ScaleIcon',
        'summary'  => 'File your Statement of Assets, Liabilities and Net Worth each year, and follow it through review.',
        'keywords' => ['saln', 'assets', 'liabilities', 'net worth', 'spouse', 'real properties', 'personal properties', 'business interests', 'relatives', 'filed', 'returned', 'annual report'],
        'access'   => ['permissions' => ['saln.create', 'saln.view_all', 'saln.review']],
        'route'    => 'saln.index',
        'audience' => ['All employees', 'SALN review committee', 'HR'],
        'overview' => [
            'The SALN is the annual disclosure required by R.A. 6713 under CSC Form No. SALN-1. Filing creates a draft that you complete section by section: real properties, personal properties, liabilities, business interests and financial connections, and relatives in government. Atlas totals your assets, liabilities and net worth.',
        ],
        'flow' => ['Draft', 'Submitted', 'Under review', 'Approved or Returned', 'Filed by HR'],
        'tasks' => [
            [
                'id'    => 'file-saln',
                'title' => 'File your SALN',
                'who'   => 'Employees',
                'steps' => [
                    'Open My SALN and choose File New SALN.',
                    'Enter the SALN year (the covered date is usually December 31) and your full legal name. Add your spouse’s details if applicable.',
                    'Save to create a draft, then complete each section and submit it for review.',
                    'If it is returned, read the committee’s remarks, correct it and submit again. Use Export PDF for the signed copy.',
                ],
                'tip' => 'The draft is yours alone until you submit. Take your time with the figures; once submitted it is locked for review.',
            ],
            [
                'id'    => 'review-saln',
                'title' => 'Review a SALN',
                'who'   => 'SALN review committee',
                'steps' => [
                    'Open For Review to see submitted SALNs waiting for the committee.',
                    'Choose Review on one and read each section, including the audit trail.',
                    'Choose Approve, or Return with the reason.',
                ],
            ],
            [
                'id'    => 'hr-saln',
                'title' => 'Track all filings',
                'who'   => 'HR',
                'steps' => [
                    'Open All SALN Records and filter by year or status (Draft, Submitted, Under Review, Approved, Returned, Filed).',
                    'Choose Mark as Filed once an approved SALN is received, and use Export PDF.',
                    'Annual Report summarizes filing status for the year.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I cannot edit my submitted SALN.', 'a' => 'Submitted SALNs are locked while under review. If the committee returns it, it becomes editable again.'],
        ],
        'routes' => ['saln.*'],
        'page_tasks' => [
            'saln.index'        => 'file-saln',
            'saln.review.index' => 'review-saln',
            'saln.hr.index'     => 'hr-saln',
        ],
        'related' => ['pds', 'hr-dashboard'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'recruitment',
        'title'    => 'Recruitment',
        'group'    => 'pay',
        'icon'     => 'BriefcaseIcon',
        'summary'  => 'Post vacancies, receive applications from the public portal, evaluate applicants and onboard placements.',
        'keywords' => ['recruitment', 'job item', 'vacancy', 'plantilla', 'applicant', 'application', 'hrmpsb', 'placement', 'onboarding', 'jobs portal', 'cos', 'job order', 'salary grade'],
        'access'   => ['permissions' => ['recruitment.view', 'recruitment.manage', 'recruitment.evaluate', 'recruitment.onboarding']],
        'route'    => 'recruitment.job-items.index',
        'audience' => ['HR', 'Recruitment officers', 'HRMPSB members', 'Campus Director'],
        'overview' => [
            'Recruitment runs from a job item to a placement. A job item describes a vacancy: engagement type, position title, plantilla item numbers where they apply, compensation, qualifications and duties. Once published it appears on the public jobs portal, where applicants apply and can track their application with a reference.',
            'Permanent, temporary, contractual and casual positions are paid by salary grade; contract of service and job order positions are paid by daily rate.',
        ],
        'flow' => ['Job item drafted', 'Approved', 'Published', 'Applications and evaluation', 'Placement', 'Onboarding'],
        'tasks' => [
            [
                'id'    => 'publish-vacancy',
                'title' => 'Publish a vacancy',
                'who'   => 'HR, Recruitment officers',
                'steps' => [
                    'Open Job Items and choose + New Job Item.',
                    'Select the engagement type, enter the position title and, where it applies, the plantilla item numbers. Set the nature of appointment, the office, and compensation. The monthly salary fills in from the salary grade table and can be overridden.',
                    'Add the qualifications (education, experience, training, eligibility), duties and responsibilities, and competencies, then save it as a Draft.',
                    'Choose Approve, then Publish. Closed vacancies are closed with Close. Cover Card and Detail Card produce artwork you can post.',
                ],
            ],
            [
                'id'    => 'evaluate-applications',
                'title' => 'Evaluate applications',
                'who'   => 'HR, HRMPSB',
                'steps' => [
                    'Open Applications and filter by stage or type. Internal applicants are marked.',
                    'Open an application to review it, then move it to the next stage or choose Reject.',
                    'Applicant Pool holds applicant records across vacancies. HRMPSB Members and Type Configuration control the evaluation panel and the settings per recruitment type.',
                ],
            ],
            [
                'id'    => 'onboard-placement',
                'title' => 'Place and onboard',
                'who'   => 'HR',
                'steps' => [
                    'Open Placements & Onboarding and filter by Pending, Active, Completed or Terminated.',
                    'Choose Onboarding on a placement to work through the onboarding checklist.',
                ],
            ],
            [
                'id'    => 'recruitment-reports',
                'title' => 'Reports and the salary grade table',
                'who'   => 'HR, Campus Director',
                'steps' => [
                    'Open Reports for recruitment figures, and Salary Grade Table for the schedule used to fill in compensation.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A vacancy does not show on the jobs portal.', 'a' => 'Only Published job items are public. Check its status in Job Items, and that it has not been closed.'],
        ],
        'routes' => [
            'recruitment.job-items.*', 'recruitment.applicants.*', 'recruitment.applications.*',
            'recruitment.placements.*', 'recruitment.types.*', 'recruitment.hrmpsb.*',
            'recruitment.reports.*', 'salary-grades.*',
        ],
        'page_tasks' => [
            'recruitment.job-items.index'    => 'publish-vacancy',
            'recruitment.applications.index' => 'evaluate-applications',
            'recruitment.placements.index'   => 'onboard-placement',
        ],
        'related' => ['hr-dashboard', 'employee-records'],
        'updated' => '2026-10-24',
    ],
];
