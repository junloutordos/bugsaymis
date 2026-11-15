<?php

/*
|--------------------------------------------------------------------------
| Dyna tool access
|--------------------------------------------------------------------------
|
| Which accounts may use each tool. A user qualifies when they are an Administrator, hold ANY listed
| permission, or hold ANY listed role. An entry with no permissions and no roles is open to every Dyna
| user (help/navigation tools). A tool missing from this file is DENIED, and a test fails until it is added.
|
| The MANCOM tools keep exactly the audience they had before Dyna opened to all employees: the roles that
| held atlas.dyna.access. Tools that already check a specific permission inside execute() list it here too.
*/

$mancom = ['roles' => ['Administrator', 'OCD', 'DivisionChief', 'CID Chief']];
$campusLeaders = ['roles' => ['Administrator', 'OCD']];

return [
    // Stream answers token by token. Turn off (DYNA_STREAMING=false) to fall back to one-shot replies.
    'streaming' => env('DYNA_STREAMING', true),

    // USD per million tokens, used only for the cost estimate in the usage view. These are ASSUMED Sonnet-class
    // rates; confirm against the Amazon Bedrock pricing page for the model in BEDROCK_INFERENCE_PROFILE_ID.
    'pricing' => ['input_per_million' => 3.0, 'output_per_million' => 15.0],

    // Voices of Amazon Nova 2 Sonic (verified in the AWS docs). The id is what the gateway sends to the model.
    'default_voice' => 'tiffany',
    'voices' => [
        'tiffany' => 'Tiffany · US English, calm female voice',
        'amy' => 'Amy · British English, soft female voice',
        'olivia' => 'Olivia · Australian English, relaxed female voice',
        'kiara' => 'Kiara · Indian English, warm female voice',
        'matthew' => 'Matthew · US English, male voice',
        'arjun' => 'Arjun · Indian English, male voice',
    ],

    // Realtime voice gateway (services/dyna-realtime). The secret comes from SSM (/crcmis/prod/DYNA_REALTIME_SECRET).
    'realtime' => [
        'url' => env('DYNA_REALTIME_URL', 'ws://localhost:8090/ws'),
        'secret' => env('DYNA_REALTIME_SECRET'),
        'token_ttl' => 60,
        'max_session_minutes' => 30,
    ],

    'tool_access' => [
        // Knowledge tools: open to every Dyna user; the help search itself filters by what the user may open.
        'search_help' => [],
        'explain_module' => [],
        'navigate_to_page' => [],

        // Actions. create_reminder only touches the user's own calendar. Leave is prepared, never filed: filing
        // carries the signer's PIN, so the person finishes it in the normal form.
        'create_reminder' => [],
        'prepare_leave_application' => ['permissions' => ['hr.leave.file']],

        // Self-service: each reads ONLY the signed-in person's own records, so every Dyna user may use them.
        'get_my_leave_credits' => [],
        'get_my_leave_applications' => [],
        'get_my_dtr_summary' => [],
        'get_my_approvals' => [],
        'get_my_requests' => [],
        'get_my_ipcr_status' => [],

        // Reports: the catalog only lists what the person's role can open (the same middleware as the page).
        'find_report' => [],
        // Software requests: anyone may look up and file their own; only reviewers may move a request along.
        'get_software_requests' => [],
        'file_software_request' => [],
        'comment_on_software_request' => [],
        'update_software_request_status' => ['permissions' => ['software-requests.manage']],
        // Error reports: anyone looks up their own; only the MIS team sees the queue (checked inside) or updates reports.
        // Document Tracking: the same visibility rule as the list (DocumentVisibility).
        'get_documents' => [],
        // Your own pay and SALN status only. SALN needs the permission to file one.
        'get_my_payslips' => [],
        'get_my_saln_status' => ['permissions' => ['saln.create']],
        'get_error_reports' => [],
        'update_error_report' => ['permissions' => ['error-reports.manage']],

        // Campus-wide analytics (MANCOM)
        'get_performance_stats' => $mancom,
        'get_requests_stats' => $mancom,
        'get_satisfaction_stats' => $mancom,
        'get_academics_stats' => $mancom,
        'get_recruitment_stats' => $mancom,
        'get_finance_stats' => $mancom,
        'get_operations_stats' => $mancom,
        'get_attention_items' => $mancom,
        'get_division_scorecard' => $mancom,
        'get_enrollment_status_breakdown' => $mancom,
        'get_gate_attendance_trend' => $mancom,
        'get_library_stats' => $mancom,
        'get_competitions_stats' => $mancom,
        'get_homeroom_attendance_summary' => $mancom,
        'get_class_schedule' => $mancom,

        // Tools that already restrict to Administrator/OCD inside execute()
        'get_headcount' => $campusLeaders,
        'get_leave_trends' => $campusLeaders,
        'get_faculty_load_distribution' => $campusLeaders,
        'get_class_record_compliance' => $campusLeaders,
        'get_teacher_attendance_stats' => $campusLeaders,

        // Tools gated by a specific permission inside execute()
        'get_employee_info' => ['permissions' => ['hr.employees.manage']],
        'get_employee_full_profile' => ['permissions' => ['hr.employees.manage']],
        'get_discipline_case_stats' => ['permissions' => ['discipline.view']],
        'get_student_info' => ['permissions' => ['students.enrollment.view', 'discipline.view']],
        'get_student_full_profile' => ['permissions' => ['students.enrollment.view']],
    ],
];
