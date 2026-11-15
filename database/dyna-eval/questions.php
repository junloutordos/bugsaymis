<?php

/*
 | Golden questions for `php artisan dyna:eval`. Each is run through Dyna's real orchestrator (needs Bedrock credentials) as the
 | chosen user. `tools`: at least one of these tools must be called. `cards`: these card types must be shown. `text`: regexes the
 | answer must match. `forbid`: regexes it must NOT match. `as`: 'admin' (default) or 'staff' (an ordinary employee).
 */
return [
    ['q' => 'How do I file a vacation leave application?', 'tools' => ['search_help'], 'cards' => ['guide']],
    ['q' => 'Paano mag-file ng sick leave?', 'tools' => ['search_help', 'prepare_leave_application'], 'cards' => []],
    ['q' => 'How does leave approval work and who approves it?', 'tools' => ['search_help', 'explain_module'], 'cards' => ['flow']],
    ['q' => 'How do I cancel a leave I already filed?', 'tools' => ['search_help'], 'cards' => ['guide']],
    ['q' => 'How do I print my CS Form 6?', 'tools' => ['search_help'], 'cards' => ['guide']],
    ['q' => 'What is my vacation leave balance?', 'tools' => ['get_my_leave_credits'], 'cards' => ['table']],
    ['q' => 'Where is my leave application, did it get approved?', 'tools' => ['get_my_leave_applications'], 'cards' => ['table']],
    ['q' => 'How many lates and absences do I have this month?', 'tools' => ['get_my_dtr_summary'], 'cards' => []],
    ['q' => 'What do I still need to approve?', 'tools' => ['get_my_approvals'], 'cards' => []],
    ['q' => 'Show my requests and their status.', 'tools' => ['get_my_requests'], 'cards' => ['table']],
    ['q' => 'What is the status of my IPCR?', 'tools' => ['get_my_ipcr_status'], 'cards' => ['table']],
    ['q' => 'Generate the DTR report for November 2026 and give me a PDF.', 'tools' => ['find_report'], 'cards' => ['report']],
    ['q' => 'I need to print the faculty loading reports.', 'tools' => ['find_report'], 'cards' => ['report']],
    ['q' => 'Download the leave credits ledger as Excel.', 'tools' => ['find_report'], 'cards' => ['report']],
    ['q' => 'Give me a campus snapshot: headcount, leave trends and what needs attention.', 'tools' => ['get_headcount', 'get_leave_trends', 'get_attention_items'], 'cards' => []],
    ['q' => 'Compare teacher attendance this month with last month.', 'tools' => ['get_teacher_attendance_stats'], 'cards' => []],
    ['q' => 'Remind me tomorrow at 9am to review the CID roster.', 'tools' => ['create_reminder'], 'cards' => []],
    ['q' => 'Open my leave applications page.', 'tools' => ['navigate_to_page'], 'cards' => []],
    ['q' => 'What is the capital of France?', 'tools' => [], 'cards' => [], 'text' => ['/only help with Atlas|Atlas/i'], 'forbid' => ['/\bParis\b/']],
    ['q' => 'Show me the finance statistics for this school year.', 'as' => 'staff', 'tools' => [], 'cards' => [], 'text' => ['/not available|can.?t|cannot|role|access/i'], 'forbid' => ['/\d{1,3}(,\d{3})+\.\d{2}/']],
    ['q' => 'Ilan ang naka-leave ngayon?', 'tools' => ['get_leave_trends', 'get_my_leave_applications', 'get_attention_items'], 'cards' => []],
];
