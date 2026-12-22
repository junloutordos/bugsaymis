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

return [
    // Health, guidance and discipline records of students are not sent to the model, which runs outside the
    // Philippines. Leave this off until the Data Protection Officer has assessed the transfer.
    'share_sensitive_student_records' => env('DYNA_SHARE_SENSITIVE_STUDENT_RECORDS', false),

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
        'leave' => ['tools' => ['get_my_leave_credits', 'get_my_leave_applications', 'prepare_leave_application', 'get_leave_trends', 'get_leave_applications', 'get_leave_credits', 'get_who_is_on_leave']],
        'dtr' => ['tools' => ['get_my_dtr_summary', 'get_attendance_monitoring', 'get_dtr_summary']],
        'wfh' => ['tools' => ['get_module_records', 'get_wfh_monitoring']],
        'gatepass' => ['tools' => ['get_module_records', 'get_gate_passes']],
        'iheat' => ['gap' => 'private: health and hazard self-assessments are never exposed through chat'],
        'online_punch' => ['tools' => ['get_module_records', 'get_online_punch_monitoring']],
        'faculty_loading' => ['tools' => ['get_faculty_load_distribution', 'get_faculty_loads']],
        'class_scheduling' => ['tools' => ['get_class_schedule']],
        'class_records' => ['tools' => ['get_class_record_compliance', 'get_class_records', 'get_student_attendance']],
        'sis' => ['tools' => ['get_student_info', 'get_enrollment_status_breakdown', 'get_student_full_profile']],
        'student_portal' => ['tools' => ['get_student_info']],
        'residence_hall' => ['tools' => ['get_module_records']],
        'rh_clinic_referral' => ['tools' => ['get_module_records']],
        'rh_nightly_monitoring' => ['tools' => ['get_module_records']],
        'discipline' => ['tools' => ['get_discipline_case_stats']],
        'student_gate' => ['tools' => ['get_gate_attendance_trend']],
        'egcu' => ['tools' => ['get_module_records']],
        'payroll' => ['tools' => ['get_my_payslips']],
        'ppmp' => ['tools' => ['get_module_records']],
        'procurement' => ['tools' => ['get_module_records']],
        'supply' => ['tools' => ['get_module_records']],
        'vehicle_requests' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'ipcr' => ['tools' => ['get_my_ipcr_status', 'get_performance_stats']],
        'saln' => ['tools' => ['get_my_saln_status']],
        'pds' => ['gap' => 'private: personal data sheets are never exposed through chat'],
        'document_tracking' => ['tools' => ['get_documents']],
        'calendar_of_activities' => ['tools' => ['get_module_records']],
        'issuances' => ['tools' => ['get_module_records']],
        'km' => ['tools' => ['get_module_records']],
        'atlas_sentinel' => ['tools' => ['get_module_records']],
        'it_job_requests' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'facility_requests' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'recruitment' => ['tools' => ['get_recruitment_stats']],
        'chat' => ['gap' => 'private: messages are never exposed through chat'],
        'my_calendar' => ['tools' => ['create_reminder']],
        'gad_dashboard' => ['gap' => 'public statistics page with no table of its own'],
        'csm_feedback' => ['tools' => ['get_satisfaction_stats']],
        'mobile_api' => ['gap' => 'system integration, no user-facing data'],
        'work_schedules' => ['tools' => ['get_module_records']],
        'hr_document_requests' => ['tools' => ['get_module_records']],
        'hr_substitutions' => ['tools' => ['get_module_records']],
        'service_records' => ['tools' => ['get_module_records']],
        'work_substitution' => ['tools' => ['get_module_records']],
        'lnd' => ['tools' => ['get_module_records']],
        'rewards' => ['tools' => ['get_module_records']],
        'committees' => ['tools' => ['get_module_records']],
        'accomplishments' => ['tools' => ['get_module_records']],
        'employee_functions' => ['tools' => ['get_module_records']],
        'wat' => ['tools' => ['get_module_records', 'get_wat_plotting_monitor', 'get_wat_status', 'get_my_wat']],
        'homeroom_attendance' => ['tools' => ['get_homeroom_attendance_summary']],
        'scm' => ['tools' => ['get_module_records']],
        'teacher_evaluation' => ['tools' => ['get_module_records']],
        'teacher_attendance' => ['tools' => ['get_teacher_attendance_stats']],
        'science_lab' => ['tools' => ['get_module_records']],
        'learn' => ['tools' => ['get_module_records']],
        'quiz' => ['tools' => ['get_module_records']],
        'library' => ['tools' => ['get_library_stats']],
        'alp' => ['tools' => ['get_module_records']],
        'competitions' => ['tools' => ['get_competitions_stats']],
        'research' => ['gap' => 'no page or table to read yet'],
        'enrollment_applications' => ['tools' => ['get_module_records']],
        'guidance' => ['tools' => ['get_module_records']],
        'student_clearance' => ['tools' => ['get_module_records']],
        'student_health' => ['tools' => ['get_module_records']],
        'sos' => ['tools' => ['get_module_records']],
        'lost_found' => ['tools' => ['get_module_records']],
        'travel' => ['tools' => ['get_requests_stats']],
        'disbursement' => ['tools' => ['get_module_records']],
        'rfq_po' => ['tools' => ['get_module_records']],
        'property' => ['tools' => ['get_module_records']],
        'coa' => ['tools' => ['get_module_records']],
        'ipcr_v2' => ['tools' => ['get_my_ipcr_status', 'get_performance_stats']],
        'submission_ratings' => ['tools' => ['get_module_records']],
        'opcr' => ['tools' => ['get_performance_stats']],
        'approvals_inbox' => ['tools' => ['get_my_approvals', 'get_attention_items']],
        'software_requests' => ['tools' => ['get_software_requests', 'file_software_request', 'comment_on_software_request', 'update_software_request_status']],
        'computer_labs' => ['tools' => ['get_module_records']],
        'ict_pms' => ['tools' => ['get_module_records']],
        'work_requests' => ['tools' => ['get_requests_stats']],
        'messengerial' => ['tools' => ['get_my_requests', 'get_requests_stats']],
        'error_reports' => ['tools' => ['get_error_reports', 'update_error_report']],
        'meetings' => ['tools' => ['get_module_records']],
        'ams' => ['tools' => ['get_module_records']],
        'announcements' => ['tools' => ['get_module_records']],
        'dyna' => ['tools' => ['search_help', 'explain_module']],
        'app_changelog' => ['tools' => ['get_module_records']],
        'executive' => ['tools' => ['get_division_scorecard', 'get_operations_stats', 'get_finance_stats', 'get_academics_stats']],
        'watchtower' => ['gap' => 'system monitor, no table of its own'],
        'notifications' => ['gap' => 'each person\'s own in-app notifications, shown by the bell'],
        'workspace_sync' => ['tools' => ['get_module_records']],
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
        // HR attendance: the Attendance Monitoring page's roster and lens (AttendanceMonitoringService), behind its permission.
        'get_attendance_monitoring' => ['permissions' => ['hr.attendance.monitor'], 'roles' => ['OCD']],
        'get_dtr_summary' => ['permissions' => ['hr.dtr.view'], 'roles' => ['OCD']],
        'get_wfh_monitoring' => ['permissions' => ['wfh.monitor'], 'roles' => ['OCD']],
        'get_online_punch_monitoring' => ['permissions' => ['hr.online-punch.monitor'], 'roles' => ['OCD']],
        // Academic data: students are reached only through the class records the person may see (DynaStudentScope).
        // The data explorer: read-only structured queries over any readable table, for the Administrator and OCD (checked again inside).
        'describe_data' => ['roles' => ['Administrator', 'OCD']],
        'query_data' => ['roles' => ['Administrator', 'OCD']],
        // Weekly Assessment Tracker: plotting monitoring (the page's own service), review status, and the teacher's own plotting.
        'get_wat_plotting_monitor' => [], // access is decided inside: administrators, OCD, chiefs (their division), coordinators (their sections)
        'get_wat_status' => [],
        'get_my_wat' => [],
        // Leave and gate passes: scope decided inside (HR/Administrator/OCD all, chiefs their division, others their own).
        'get_leave_applications' => [],
        'get_leave_credits' => [],
        'get_who_is_on_leave' => [],
        'get_gate_passes' => [],
        'get_class_records' => [],
        'get_student_attendance' => [],
        'get_faculty_loads' => ['permissions' => ['faculty_loading.view', 'faculty_loading.view_own'], 'roles' => ['OCD']],
        'get_documents' => [],
        // Your own pay and SALN status only. SALN needs the permission to file one.
        'get_my_payslips' => [],
        // Generic read-only lookup over the modules in ModuleLookupCatalog; each is limited to your own rows or a campus-wide list and gated by the module's own page access.
        'get_module_records' => [],
        'get_my_saln_status' => [], // own status needs a SALN of your own; the Administrator and OCD can name an employee (checked inside)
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
        'get_headcount' => $mancom, // scoped by DynaScope: whole campus for Administrator/OCD, the division for Division Chief and CID Chief
        'get_leave_trends' => $mancom, // scoped by DynaScope: whole campus for Administrator/OCD, the division for Division Chief and CID Chief
        'get_faculty_load_distribution' => $mancom, // scoped by DynaScope: whole campus for Administrator/OCD, the division for Division Chief and CID Chief
        'get_class_record_compliance' => $mancom, // scoped by DynaScope: whole campus for Administrator/OCD, the division for Division Chief and CID Chief
        'get_teacher_attendance_stats' => $mancom, // scoped by DynaScope: whole campus for Administrator/OCD, the division for Division Chief and CID Chief

        // Tools gated by a specific permission inside execute()
        'get_employee_info' => ['permissions' => ['hr.employees.manage'], 'roles' => ['OCD']],
        'get_employee_full_profile' => ['permissions' => ['hr.employees.manage'], 'roles' => ['OCD']],
        'get_discipline_case_stats' => ['permissions' => ['discipline.view'], 'roles' => ['OCD']],
        'get_student_info' => ['permissions' => ['students.enrollment.view', 'discipline.view'], 'roles' => ['OCD']],
        'get_student_full_profile' => ['permissions' => ['students.enrollment.view'], 'roles' => ['OCD']],
    ],
];
