<?php

namespace App\Services\Atlas\Dyna\ModuleLookups;

/**
 * The Atlas modules Dyna can read through the generic lookup (get_module_records), and exactly how each may be read.
 *
 * Every entry is deliberately narrow:
 *  - route: the module's own page. A person who cannot open that page (its role/permission middleware) gets nothing.
 *  - modes: 'mine' lists rows by the person's role scope (own rows, their division's, or everyone's: see DynaScope); 'shared'
 *    lists campus-wide rows for modules meant for everyone who can open the page; 'all_only' is for data with no personal
 *    owner and is shown only to the Administrator and OCD.
 *  - where: fixed filters (for example only visible rows).
 * Chat (private messages) and personal data sheets are never here.
 */
class ModuleLookupCatalog
{
    /** @param  array<string, array<string, mixed>>|null  $adapters */
    public function __construct(private readonly ?array $adapters = null) {}

    /** @return array<string, array{label:string,table:string,owner:?string,route:string,modes:list<string>,where?:array<string,mixed>}> */
    public function all(): array
    {
        return $this->adapters ?? self::DEFAULT;
    }

    private const DEFAULT = [
        'wfh' => ['label' => 'WFH Attendance', 'table' => 'wfh_attendances', 'owner' => 'user_id', 'route' => 'hr.wfh.index', 'modes' => ['mine']],
        'online_punch' => ['label' => 'Online Time Punch', 'table' => 'online_time_punches', 'owner' => 'user_id', 'route' => 'hr.online-punch.index', 'modes' => ['mine']],
        'work_schedules' => ['label' => 'Work Schedules', 'table' => 'employee_schedules', 'owner' => 'user_id', 'route' => 'hr.schedules.index', 'modes' => ['mine']],
        'hr_document_requests' => ['label' => 'HR Document Requests', 'table' => 'hr_document_requests', 'owner' => 'requester_id', 'route' => 'hr.document-requests.index', 'modes' => ['mine']],
        'service_records' => ['label' => 'Service Records & Credits', 'table' => 'service_credit_records', 'owner' => 'user_id', 'route' => 'hr.service-records.index', 'modes' => ['mine']],
        'lnd' => ['label' => 'Learning & Development', 'table' => 'training_records', 'owner' => 'user_id', 'route' => 'lnd.programs.index', 'modes' => ['mine']],
        'accomplishments' => ['label' => 'My Accomplishments', 'table' => 'accomplishments', 'owner' => 'user_id', 'route' => 'my-accomplishments.index', 'modes' => ['mine']],
        'employee_functions' => ['label' => 'Employee Functions', 'table' => 'employee_functions', 'owner' => 'user_id', 'route' => 'workdistribution.index', 'modes' => ['mine']],
        'lost_found' => ['label' => 'Lost & Found (reported by me)', 'table' => 'lost_found_items', 'owner' => 'reporter_user_id', 'route' => 'lost-found.index', 'modes' => ['mine']],
        'computer_labs' => ['label' => 'Computer Laboratory bookings', 'table' => 'computer_lab_bookings', 'owner' => 'requested_by', 'route' => 'computer-labs.index', 'modes' => ['mine']],
        'rewards' => ['label' => 'Rewards nominations I made', 'table' => 'gantimpala_nominations', 'owner' => 'nominator_user_id', 'route' => 'rewards.dashboard', 'modes' => ['mine']],
        'ams' => ['label' => 'Activity Management', 'table' => 'ams_activities', 'owner' => 'user_id', 'route' => 'ams.activities.index', 'modes' => ['mine']],
        'alp' => ['label' => 'ALP activities I prepared', 'table' => 'alp_activities', 'owner' => 'prepared_by', 'route' => 'alp.index', 'modes' => ['mine']],
        'scm' => ['label' => 'SCM packets I submitted', 'table' => 'scm_packets', 'owner' => 'submitted_by', 'route' => 'scm.index', 'modes' => ['mine']],
        'disbursement' => ['label' => 'Disbursement Vouchers I created', 'table' => 'disbursement_vouchers', 'owner' => 'created_by', 'route' => 'dv.index', 'modes' => ['mine']],
        'rfq_po' => ['label' => 'RFQs I created', 'table' => 'rfqs', 'owner' => 'created_by', 'route' => 'rfq.index', 'modes' => ['mine']],
        'ict_pms' => ['label' => 'ICT Preventive Maintenance I created', 'table' => 'ict_pms', 'owner' => 'created_by', 'route' => 'ict-pms.index', 'modes' => ['mine']],
        'quiz' => ['label' => 'Live Quiz sessions I host', 'table' => 'quiz_sessions', 'owner' => 'host_user_id', 'route' => 'quiz.index', 'modes' => ['mine']],
        'submission_ratings' => ['label' => 'Submission rating reports I prepared', 'table' => 'submission_rating_reports', 'owner' => 'prepared_by_id', 'route' => 'submission-rating.index', 'modes' => ['mine']],
        'issuances' => ['label' => 'Official Issuances I created', 'table' => 'issuances', 'owner' => 'created_by', 'route' => 'issuances.index', 'modes' => ['mine']],
        'announcements' => ['label' => 'Announcements I posted', 'table' => 'announcements', 'owner' => 'created_by', 'route' => 'announcements.index', 'modes' => ['mine']],
        // Campus-wide by design: everyone who can open the page sees the same list.
        'calendar_of_activities' => ['label' => 'Calendar of Activities', 'table' => 'calendar_activities', 'owner' => 'created_by', 'route' => 'planning.calendar.index', 'modes' => ['mine', 'shared']],
        'app_changelog' => ['label' => 'Changelog & Releases', 'table' => 'app_versions', 'owner' => null, 'route' => 'changelog.index', 'modes' => ['shared'], 'where' => ['is_visible' => 1]],
        // Administrator and OCD only (modes 'all_only'): campus-wide, sensitive or role-specific data that has no personal owner.
        // Anyone else is told Dyna cannot read it yet. Only the reference, a title, the status and the date are ever shown.
        'guidance' => ['label' => 'Guidance consultations', 'table' => 'guidance_consultations', 'owner' => null, 'route' => 'guidance.dashboard', 'modes' => ['all_only']],
        'student_health' => ['label' => 'Student health records', 'table' => 'student_medical_history', 'owner' => null, 'route' => 'students.health.index', 'modes' => ['all_only']],
        'sos' => ['label' => 'SOS alerts', 'table' => 'sos_alerts', 'owner' => null, 'route' => 'sos.index', 'modes' => ['all_only']],
        'student_clearance' => ['label' => 'Student clearances', 'table' => 'student_clearances', 'owner' => null, 'route' => 'student-clearance.index', 'modes' => ['all_only']],
        'enrollment_applications' => ['label' => 'Online enrollment applications', 'table' => 'enrollment_applications', 'owner' => null, 'route' => 'registrar.enrollment-applications.index', 'modes' => ['all_only']],
        'rh_clinic_referral' => ['label' => 'Dormers clinic referrals', 'table' => 'rh_clinic_referrals', 'owner' => null, 'route' => 'rh.clinic-referrals.index', 'modes' => ['all_only']],
        'rh_nightly_monitoring' => ['label' => 'Dorm nightly monitoring', 'table' => 'rh_nightly_records', 'owner' => null, 'route' => 'rh.nightly.index', 'modes' => ['all_only']],
        'residence_hall' => ['label' => 'Residence Hall interns', 'table' => 'rh_interns', 'owner' => null, 'route' => 'rh.dashboard', 'modes' => ['all_only']],
        'committees' => ['label' => 'Committees', 'table' => 'committees', 'owner' => null, 'route' => 'pm-committees.index', 'modes' => ['all_only']],
        'procurement' => ['label' => 'Procurement', 'table' => 'procurements', 'owner' => null, 'route' => 'procurements.index', 'modes' => ['all_only']],
        'ppmp' => ['label' => 'PPMP items', 'table' => 'ppmp_items', 'owner' => null, 'route' => 'ppmp.index', 'modes' => ['all_only']],
        'supply' => ['label' => 'Supply items', 'table' => 'supply_items', 'owner' => null, 'route' => 'supply.items.index', 'modes' => ['all_only']],
        'property' => ['label' => 'Property items', 'table' => 'property_items', 'owner' => null, 'route' => 'property.items.index', 'modes' => ['all_only']],
        'meetings' => ['label' => 'Meetings', 'table' => 'meetings', 'owner' => null, 'route' => 'meetings.index', 'modes' => ['all_only']],
        'work_substitution' => ['label' => 'Work Substitution Plans', 'table' => 'work_substitution_plans', 'owner' => null, 'route' => 'work-substitution-plans.index', 'modes' => ['all_only']],
        'hr_substitutions' => ['label' => 'Substitutions', 'table' => 'substitutions', 'owner' => null, 'route' => 'hr.substitutions.index', 'modes' => ['all_only']],
        'teacher_evaluation' => ['label' => 'Teacher evaluation forms', 'table' => 'teacher_eval_forms', 'owner' => null, 'route' => 'cid.teacher-evaluations.index', 'modes' => ['all_only']],
        'wat' => ['label' => 'Weekly Assessment Tracker reviews', 'table' => 'wat_reviews', 'owner' => null, 'route' => 'class-records.wat.index', 'modes' => ['all_only']],
        'science_lab' => ['label' => 'Science Lab equipment requests', 'table' => 'lab_equipment_requests', 'owner' => null, 'route' => 'science-lab.dashboard', 'modes' => ['all_only']],
        'learn' => ['label' => 'Learn courses', 'table' => 'learn_courses', 'owner' => null, 'route' => 'learn.index', 'modes' => ['all_only']],
        'atlas_sentinel' => ['label' => 'ICT equipment', 'table' => 'ict_equipments', 'owner' => null, 'route' => 'atlas-sentinel.health-dashboard', 'modes' => ['all_only']],
        'km' => ['label' => 'KM / OED Issuances', 'table' => 'oed_issuances', 'owner' => null, 'route' => 'km.index', 'modes' => ['all_only']],
        'gatepass' => ['label' => 'Gate Pass', 'table' => 'gatepass', 'owner' => null, 'route' => 'gatepass.index', 'modes' => ['all_only']],
        'egcu' => ['label' => 'EGCU academic standing', 'table' => 'egcu_academic_standing', 'owner' => null, 'route' => 'students.index', 'modes' => ['all_only']],
        'coa' => ['label' => 'COA certificates', 'table' => 'coa_certificates', 'owner' => null, 'route' => 'coa.index', 'modes' => ['all_only']],
        'workspace_sync' => ['label' => 'Workspace Sync proposals', 'table' => 'workspace_sync_proposals', 'owner' => null, 'route' => 'atlas.workspace-sync.index', 'modes' => ['all_only']],
    ];
}
