<?php

/*
| Delegation of approval authority (Special Order backed). Lists here are the PROPOSED ones from
| docs/superpowers/specs/2026-12-09-approval-flow-audit.md; the owner confirms them before release.
*/
return [
    // Roles (names as in `roles`) whose holders can delegate their approvals. Structural approvers
    // (division chiefs, unit heads, academic unit heads, ACIDAA) are detected from their own tables.
    'approver_roles' => ['DivisionChief', 'FAD Chief', 'GSU Head', 'OCD', 'CID Chief'],

    // Approvers with no named role, found by the one permission that makes them the approver. Deliberately short:
    // broad permissions (e.g. hr.leave.approve) would make every HR officer a delegator.
    'approver_permissions' => ['rh.housekeeping.review', 'coa.approve'],

    // Approval flows a delegate may never decide for someone else (personal certifications etc.).
    'non_delegable' => [
        'scm_packet_signatures', 'delegation_requests', 'saln', 'pds', 'payroll_certification',
        // ALP signatures are the officers' own (the module allows no administrator override either); the owner may open them later.
        'alp_cycles', 'alp_reports', 'alp_certificates', 'alp_anecdotals', 'alp_activities',
    ],

    // Issuance type whose released issuances may be tagged as the Special Order.
    'so_issuance_type' => 'SO',

    // Inbox types where an approved delegation takes effect. Each flow is added only once its module
    // honours ActingFor (see docs/superpowers/plans/2026-12-09-approver-delegation-phase2.md).
    'honoured_types' => ['vehicle_requests', 'it_job_requests', 'facility_requests', 'work_requests', 'service_requests', 'gate_passes', 'messengerial_requests', 'leave_applications', 'hr_document_requests', 'leave_cancellations', 'gate_pass_cancellations',
        'class_record_quarters', 'class_record_unlock_requests', 'wat_reviews', 'ila_compliance_summaries', 'ila_monitoring_reports', 'submission_rating_reports', 'work_substitution_plans', 'rh_housekeeping_batches', 'coa_requests', 'computer_lab_schedules', 'class_schedules', 'pms_schedules', 'assessment_deletion_requests'],

    // Plain-language names shown on the Delegation page for the honoured types.
    'type_labels' => [
        'vehicle_requests' => 'Vehicle requests', 'it_job_requests' => 'IT job requests', 'facility_requests' => 'Facility requests',
        'work_requests' => 'Work requests', 'service_requests' => 'Service requests', 'messengerial_requests' => 'Messengerial requests',
        'gate_passes' => 'Gate passes', 'leave_applications' => 'Leave applications', 'hr_document_requests' => 'HR document requests',
        'leave_cancellations' => 'Leave cancellations', 'gate_pass_cancellations' => 'Gate pass cancellations',
        'class_record_quarters' => 'Quarter grade approvals', 'class_record_unlock_requests' => 'Grade unlock requests', 'wat_reviews' => 'Weekly Assessment Tracker reviews',
        'ila_compliance_summaries' => 'ILA compliance summaries', 'ila_monitoring_reports' => 'ILA monitoring reports', 'submission_rating_reports' => 'Submission rating reports',
        'work_substitution_plans' => 'Work substitution plans', 'rh_housekeeping_batches' => 'Housekeeping checklists', 'coa_requests' => 'Certificates of Appearance', 'computer_lab_schedules' => 'Computer lab schedules', 'class_schedules' => 'Class schedules', 'pms_schedules' => 'PMS schedules', 'assessment_deletion_requests' => 'Assessment deletion requests',
    ],

    'max_scan_mb' => 10,
];
