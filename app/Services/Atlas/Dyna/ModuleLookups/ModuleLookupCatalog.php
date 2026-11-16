<?php

namespace App\Services\Atlas\Dyna\ModuleLookups;

/**
 * The Atlas modules Dyna can read through the generic lookup (get_module_records), and exactly how each may be read.
 *
 * Every entry is deliberately narrow:
 *  - route: the module's own page. A person who cannot open that page (its role/permission middleware) gets nothing.
 *  - modes: 'mine' lists only rows the signed-in person owns (via `owner`); 'shared' lists campus-wide rows and is
 *    granted only to modules whose data is meant for everyone who can open the page.
 *  - where: fixed filters (for example only visible rows).
 * Anything private or sensitive (guidance, student health, SOS, chat, dorm clinic referrals...) is NOT here.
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
    ];
}
