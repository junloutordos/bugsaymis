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

    // Which Dyna tools answer questions about each Atlas module (config/atlas-modules.php keys). A module without tools is a
    // known gap: Dyna can still explain it from the help library, but cannot read its data. DynaModuleCoverageTest fails when a
    // module key is missing here, so a new module forces a decision, and when a named tool does not exist.
    'module_coverage' => [
        'employees' => ['tools' => ['get_employee_info', 'get_employee_full_profile', 'get_headcount']],
        'leave' => ['tools' => ['get_my_leave_credits', 'get_my_leave_applications', 'prepare_leave_application', 'get_leave_trends']],
        'dtr' => ['tools' => ['get_my_dtr_summary']],
        'wfh' => ['gap' => true],
        'gatepass' => ['gap' => true],
        'online_punch' => ['gap' => true],
        'faculty_loading' => ['tools' => ['get_faculty_load_distribution']],
        'class_scheduling' => ['tools' => ['get_class_schedule']],
        'class_records' => ['tools' => ['get_class_record_compliance']],
        'sis' => ['tools' => ['get_student_info', 'get_enrollment_status_breakdown', 'get_student_full_profile']],
        'student_portal' => ['tools' => ['get_student_info']],
        'residence_hall' => ['gap' => true],
        'rh_clinic_referral' => ['gap' => true],
        'rh_nightly_monitoring' => ['gap' => true],
        'discipline' => ['tools' => ['get_discipline_case_stats']],
        'student_gate' => ['tools' => ['get_gate_attendance_trend']],
        'egcu' => ['gap' => true],
        'payroll' => ['tools' => ['get_my_payslips']],
        'ppmp' => ['gap' => true],
        'procurement' => ['gap' => true],
        'supply' => ['gap' => true],
        'vehicle_requests' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'ipcr' => ['tools' => ['get_my_ipcr_status', 'get_performance_stats']],
        'saln' => ['tools' => ['get_my_saln_status']],
        'pds' => ['gap' => true],
        'document_tracking' => ['tools' => ['get_documents']],
        'calendar_of_activities' => ['gap' => true],
        'issuances' => ['gap' => true],
        'km' => ['gap' => true],
        'atlas_sentinel' => ['gap' => true],
        'it_job_requests' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'facility_requests' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'recruitment' => ['tools' => ['get_recruitment_stats']],
        'chat' => ['gap' => true],
        'my_calendar' => ['tools' => ['create_reminder']],
        'gad_dashboard' => ['gap' => true],
        'csm_feedback' => ['tools' => ['get_satisfaction_stats']],
        'mobile_api' => ['gap' => true],
        'work_schedules' => ['gap' => true],
        'hr_document_requests' => ['gap' => true],
        'hr_substitutions' => ['gap' => true],
        'service_records' => ['gap' => true],
        'work_substitution' => ['gap' => true],
        'lnd' => ['gap' => true],
        'rewards' => ['gap' => true],
        'committees' => ['gap' => true],
        'accomplishments' => ['gap' => true],
        'employee_functions' => ['gap' => true],
        'wat' => ['gap' => true],
        'homeroom_attendance' => ['tools' => ['get_homeroom_attendance_summary']],
        'scm' => ['gap' => true],
        'teacher_evaluation' => ['gap' => true],
        'teacher_attendance' => ['tools' => ['get_teacher_attendance_stats']],
        'science_lab' => ['gap' => true],
        'learn' => ['gap' => true],
        'quiz' => ['gap' => true],
        'library' => ['tools' => ['get_library_stats']],
        'alp' => ['gap' => true],
        'competitions' => ['tools' => ['get_competitions_stats']],
        'research' => ['gap' => true],
        'enrollment_applications' => ['gap' => true],
        'guidance' => ['gap' => true],
        'student_clearance' => ['gap' => true],
        'student_health' => ['gap' => true],
        'sos' => ['gap' => true],
        'lost_found' => ['gap' => true],
        'travel' => ['tools' => ['get_requests_stats']],
        'disbursement' => ['gap' => true],
        'rfq_po' => ['gap' => true],
        'property' => ['gap' => true],
        'coa' => ['gap' => true],
        'ipcr_v2' => ['tools' => ['get_my_ipcr_status', 'get_performance_stats']],
        'submission_ratings' => ['gap' => true],
        'opcr' => ['tools' => ['get_performance_stats']],
        'approvals_inbox' => ['tools' => ['get_my_approvals', 'get_attention_items']],
        'software_requests' => ['tools' => ['get_software_requests', 'file_software_request', 'comment_on_software_request', 'update_software_request_status']],
        'computer_labs' => ['gap' => true],
        'ict_pms' => ['gap' => true],
        'work_requests' => ['tools' => ['get_requests_stats']],
        'messengerial' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'error_reports' => ['tools' => ['get_error_reports', 'update_error_report']],
        'meetings' => ['gap' => true],
        'ams' => ['gap' => true],
        'announcements' => ['gap' => true],
        'dyna' => ['tools' => ['search_help', 'explain_module']],
        'app_changelog' => ['gap' => true],
        'executive' => ['tools' => ['get_division_scorecard', 'get_operations_stats', 'get_finance_stats', 'get_academics_stats']],
        'watchtower' => ['gap' => true],
        'notifications' => ['gap' => true],
        'workspace_sync' => ['gap' => true],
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
