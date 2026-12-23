<?php

namespace App\Services;

use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Turns raw audit_logs rows into plain-language entries for non-technical readers.
 * Read-time only: nothing here changes what AuditLogger writes.
 */
class AuditLogPresenter
{
    /** Columns that change on every save and say nothing to a reader. */
    public const NOISE_FIELDS = ['id', 'created_at', 'updated_at', 'deleted_at', 'remember_token', 'email_verified_at'];

    /** Values we never show, only that they changed. */
    public const SENSITIVE_FIELDS = ['password', 'pin', 'pin_hash', 'api_token', 'token', 'secret', 'two_factor_secret', 'two_factor_recovery_codes'];

    /** Action type => regex over the stored action code. Shared by the SQL filter and the labeller. */
    public const CATEGORIES = [
        'impersonation' => ['label' => 'Proxy', 'color' => 'orange', 'pattern' => '^impersonation[.]'],
        'added'    => ['label' => 'Added',            'color' => 'green',  'pattern' => '(^|[._])(add|added|create|created|prepared|submitted|recipients_added)$|_added$|_created$'],
        'changed'  => ['label' => 'Changed',          'color' => 'blue',   'pattern' => '(^|[._])(edit|edited|update|updated|keep|unchanged|amended|reopened|set_current|status_changed|permissions_changed|roles_changed|role_changed|under_review|forward)$|_changed$|_updated$|_amended$'],
        'deleted'  => ['label' => 'Deleted / removed', 'color' => 'red',    'pattern' => '(^|[._])(delete|deleted|remove|removed|revoked|drop|archive|archived|ended|closed|hide)$|_deleted$|_removed$|_revoked$|_archived$|_ended$|_closed$'],
        'approved' => ['label' => 'Approved / signed', 'color' => 'indigo', 'pattern' => '(^|[._])(approve|approved|endorse|endorsed|sign|signed|release|released|awarded|file)$'],
        'declined' => ['label' => 'Declined',         'color' => 'orange', 'pattern' => '(^|[._])(decline|declined|reject|rejected)$'],
        'access'   => ['label' => 'Sign in / out',    'color' => 'slate',  'pattern' => '^(login|logout)$'],
        'viewed'   => ['label' => 'Viewed / exported', 'color' => 'slate',  'pattern' => '(^|[._])(export|exported|view|scan_view|packet_view|notes_view|own_packet|pdf_generated|audio)$'],
    ];

    /** Plain phrases for action codes that do not read well when auto-humanised. */
    public const PHRASES = [
        'ipcr.rater_rule.saved' => 'Changed who rates an IPCR item',
        'ipcr.row.rated' => 'Rated an IPCR row',
        'ipcr.row.reassigned' => 'Reassigned an IPCR row to another rater',
        'ipcr.row.rating_cleared' => 'Cleared an IPCR row score because the row changed or its rater did not enter it',
        'ipcr.row.na_requested' => 'Marked an IPCR row not applicable',
        'ipcr.row.na_withdrawn' => 'Withdrew a not-applicable mark on an IPCR row',
        'ipcr.row.na_confirmed' => 'Confirmed an IPCR row as not applicable',
        'ipcr.rater_rule.removed' => 'Removed an IPCR rating rule',
        'ipcr.rater_rule.mapped' => 'Set the IPCR rater on work plans',
        'ipcr.work_plan.removed' => 'Deleted a work distribution plan',
        'ipcr.performance_indicator.removed' => 'Deleted a performance indicator',
        'ipcr.function_request.filed' => 'Asked to add or remove a function on an IPCR',
        'ipcr.function_request.approved' => 'Approved a function request on an IPCR',
        'ipcr.function_request.declined' => 'Declined a function request on an IPCR',
        'ipcr.function_request.cancelled' => 'Withdrew a function request on an IPCR',
        'request_center.catalogue_saved' => 'Changed a requestable document or its workflow',
        'committee_issuance_drafted' => 'Drafted a committee issuance',
        'committee_issuance_returned' => 'Returned a committee issuance',
        'committee_meeting_scheduled' => 'Scheduled a committee meeting',
        'delegation.acted' => 'Acted for someone under a delegation of authority',
        'scm.adjustments.character_fill_blank' => 'Filled in blank character ratings',
        'watchtower.cost.viewed' => 'Viewed WatchTower AWS cost analytics',
        'watchtower.usage.viewed' => 'Viewed WatchTower usage analytics',
        'watchtower.live_access.viewed' => 'Viewed the WatchTower live access map',
        'watchtower.security.viewed' => 'Viewed WatchTower threat signals',
        'watchtower.live_access.switched' => 'Switched WatchTower live access collection or its tab on or off',
        'signature.activity.viewed' => "Viewed someone's signature activity",
        'user.suspended' => 'Suspended a user account',
        'policy.published' => 'Published a policy version',
        'policy.rescheduled' => 'Changed the date a policy must be accepted by',
        'policy.withdrawn' => 'Withdrew a published policy',
        'pds.signed' => 'Digitally signed their Personal Data Sheet',
        'system_setting.updated' => 'Changed a system setting',
        'digest.type_updated' => 'Changed a digest setting in Newsletter Studio',
        'digest.test_sent' => 'Sent themselves a test digest',
        'digest.preview_as' => 'Previewed a digest as another person',
        'digest.resend_failed' => 'Re-sent the failed emails of a digest edition',
        'status.incident_opened' => 'Posted a status page incident',
        'status.incident_updated' => 'Updated a status page incident',
        'status.incident_resolved' => 'Resolved a status page incident',
        'status.maintenance_scheduled' => 'Scheduled a status page maintenance window',
        'status.maintenance_cancelled' => 'Cancelled a status page maintenance window',
        'user.unsuspended' => 'Reinstated a suspended user account',
        'signature.pin_set' => 'Set a digital signature PIN',
        'signature.pin_changed' => 'Changed their digital signature PIN',
        'signature.image_replaced' => 'Replaced their digital signature image',
        'signature.image_removed' => 'Removed their digital signature image',
        'signature.locked' => 'Locked their digital signing',
        'signature.unlocked' => 'Unlocked their digital signing',
        'signature.passkey_enabled' => 'Turned on passkey signing',
        'signature.passkey_disabled' => 'Turned off passkey signing',
        'signature.admin_reset' => 'Reset digital signature credentials (administrator)',
        'mfa.enrolled' => 'Set up multi-factor sign-in',
        'mfa.challenge_passed' => 'Entered a sign-in code',
        'mfa.challenge_failed' => 'Entered a wrong sign-in code',
        'mfa.lockout' => 'Was temporarily locked out after too many wrong sign-in codes',
        'mfa.recovery_used' => 'Signed in with a recovery code',
        'mfa.codes_regenerated' => 'Generated a new set of recovery codes',
        'mfa.device_trusted' => 'Chose to trust a browser for 30 days',
        'mfa.device_revoked' => 'Removed a trusted browser',
        'mfa.policy_updated' => 'Changed when multi-factor sign-in becomes required',
        'mfa.exemption_granted' => 'Exempted someone from multi-factor sign-in',
        'mfa.exemption_revoked' => 'Removed someone\'s multi-factor exemption',
        'mfa.admin_reset' => 'Reset someone\'s multi-factor sign-in',
        'mfa.passkey_added' => 'Added a passkey',
        'mfa.passkey_renamed' => 'Renamed a passkey',
        'mfa.passkey_removed' => 'Removed a passkey',
        'mfa.passkey_used' => 'Signed in with a passkey',
        'mfa.passkey_failed' => 'Tried a passkey that was not accepted',
        'mfa.passkey_clone_suspected' => 'A passkey reported an out-of-order counter, which can mean it was copied',
        'mfa.dyna_cutover' => 'Signed everyone out of Dyna when two-step sign-in became required',
        'mfa.reminder_sent' => 'Sent multi-factor setup reminders',
        'mfa.step_up_passed' => 'Confirmed their identity before a sensitive action',
        'dyna.action.confirmed' => 'Did something through Dyna after confirming it',
        'dyna.action.failed' => 'Asked Dyna to do something that could not be completed',
        'dyna.action.cancelled' => 'Cancelled something Dyna had prepared',
        'dyna.voice.started' => 'Started a voice conversation with Dyna',
        'dyna.access.granted' => 'Gave someone access to Dyna',
        'dyna.access.denied' => 'Blocked someone from using Dyna',
        'dyna.access.cleared' => 'Removed a Dyna access exception',
        'dyna.access.settings' => 'Changed a person\'s Dyna limits',
        'dyna.access.switch' => 'Changed the Dyna master settings',
        'dyna.access.role_granted' => 'Turned Dyna on for a role',
        'dyna.access.role_revoked' => 'Turned Dyna off for a role',
        'impersonation.action' => 'Made a change while viewing as another user',
        'impersonation.started' => 'Started viewing as another user',
        'impersonation.ended' => 'Stopped viewing as another user',
        'impersonation.expired' => 'A proxy session reached its time limit',
        'impersonation.blocked' => 'Was stopped from doing something not allowed while viewing as another user',
        'impersonation.rehearsal' => 'Tried a signing action in rehearsal (nothing was saved)',
        'impersonation.commit_mode' => 'Switched real-signing mode on the dev copy while viewing as another user',
        'impersonation.pin_reset' => 'Set a signature PIN on the dev copy while viewing as another user',
        'impersonation.mail_suppressed' => 'An email was held back because the Administrator was viewing as another user',
        'payroll_variance_run' => 'Compared a payroll with the Accountant\'s Excel',
        'payroll_history_imported' => 'Imported payroll history from Accounting\'s Excel',
        'payroll_signatory_updated' => 'Changed a payroll signatory slot',
        'payroll_submitted' => 'Submitted a payroll for certification',
        'payroll_signed' => 'Signed a payroll certification',
        'payroll_reopened' => 'Reopened a certified payroll',
        'payroll_released' => 'Released a payroll',
        'payroll_scan_uploaded' => 'Filed the wet-signed payroll scan',
        'payroll_loan_created' => 'Recorded an employee loan',
        'payroll_loan_updated' => 'Changed an employee loan',
        'payroll_loan_paused' => 'Paused an employee loan',
        'payroll_loan_resumed' => 'Resumed an employee loan',
        'payroll_loan_cancelled' => 'Cancelled an employee loan',
        'payroll_loan_adjusted' => 'Adjusted an employee loan balance',
        'payroll_loan_posted' => 'Posted loan payments for a payroll',
        'payroll_salary_basis_set' => 'Set an employee\'s salary basis',
        'payroll_salary_basis_seeded' => 'Seeded salary bases from the last payroll upload',
        'payroll_period_created' => 'Started a payroll period',
        'payroll_period_updated' => 'Edited payroll period details',
        'payroll_computed' => 'Computed a payroll period',
        'payroll_amount_set' => 'Changed a payroll amount',
        'payroll_override_cleared' => 'Restored a payroll amount to the computed value',
        'payroll_days_set' => 'Changed the working days used for a payroll row',
        'payroll_employee_added' => 'Added an employee to a payroll period',
        'payroll_employee_removed' => 'Removed an employee from a payroll period',
        'login' => 'Signed in',
        'logout' => 'Signed out',
        'add' => 'Added',
        'edit' => 'Changed',
        'delete' => 'Deleted',
        'approve' => 'Approved',
        'decline' => 'Declined',
        'report.exported' => 'Exported a report',
        'software_request.deleted' => 'Deleted a software request',
        'class_record.setup_coordinator_edit' => 'Changed a class record Setup as Homeroom Coordinator',
        'rbac.role_created' => 'Created a role',
        'rbac.role_updated' => 'Updated a role',
        'rbac.role_deleted' => 'Deleted a role',
        'rbac.role_permissions_changed' => 'Changed the permissions of a role',
        'rbac.roles_changed' => "Changed a person's roles",
        'rbac.delegation_created' => 'Started a delegation of access',
        'rbac.delegation_ended' => 'Ended a delegation of access',
        'admin.guard_pin.set' => "Set a security guard's PIN",
        'admin.guard_pin.status' => "Turned a security guard's PIN on or off",
        'lock_schedule_scope' => 'Locked a class schedule',
        'unlock_schedule_scope' => 'Unlocked a class schedule',
        'committee_amended' => 'Amended a committee',
        'hazard_committee_linked' => 'Linked the Hazard Pay module to a committee',
        'hazard_statements_published' => 'Sent Hazard Pay statements to employees for review',
        'hazard_statement_confirmed' => 'Confirmed their Hazard Pay statement',
        'hazard_statement_concern' => 'Raised a concern on their Hazard Pay statement',
        'hazard_statement_decided' => 'Answered an employee\'s concern on their Hazard Pay statement',
        'hazard_statements_republished' => 'Sent revised Hazard Pay statements to employees',
        'hazard_window_closed' => 'Closed the employee review of a Hazard Pay period',
        'hazard_window_extended' => 'Extended the employee review of a Hazard Pay period',
        'hazard_statements_reminded' => 'Reminded employees to review their Hazard Pay statement',
        'hazard_review_submitted' => 'Submitted a Hazard Pay period for committee review',
        'hazard_review_endorsed' => 'Endorsed a Hazard Pay period',
        'hazard_review_returned' => 'Returned a Hazard Pay period to the preparer',
        'hazard_review_reopened' => 'Reopened a Hazard Pay period',
        'hazard_note_updated' => 'Edited Hazard Pay remarks for an employee',
        'study_leave_tagged'  => 'Recorded study leave for an employee',
        'study_leave_updated' => 'Updated an employee\'s study leave',
        'study_leave_removed' => 'Removed an employee\'s study leave',
        'hazard_risk_level_recorded' => 'Recorded a hazard risk level',
        'iheat_submitted' => 'Submitted an iHEAT self-assessment',
        'iheat_adjusted' => 'Adjusted a component of an iHEAT self-assessment',
        'iheat_approved' => 'iHEAT self-assessment approved by the committee',
        'iheat_returned' => 'Returned an iHEAT self-assessment to the employee',
        'iheat_declined' => 'Declined an iHEAT self-assessment',
        'iheat_cycle_opened' => 'Opened an iHEAT assessment cycle',
        'iheat_cycle_closed' => 'Closed an iHEAT assessment cycle',
        'iheat_rubric_updated' => 'Updated the iHEAT rubric',
        'hazard_dtr_view' => 'Viewed an employee\'s DTR from the Hazard Pay module',
        'committee_member_added' => 'Added a committee member',
        'committee_member_removed' => 'Removed a committee member',
        'committee_revoked' => 'Revoked a committee',
        'committee_role_changed' => "Changed a committee member's role",
        'committee_task_created' => 'Added a committee task',
        'committee_task_deleted' => 'Deleted a committee task',
        'ipcr_created' => 'Created an IPCR',
        'ipcr_updated' => 'Updated an IPCR',
        'ipcr_deleted' => 'Deleted an IPCR',
        'ipcr_status_changed' => 'Moved an IPCR to a new status',
        'ipcr_v2_status_changed' => 'Moved an IPCR to a new status',
        'ipcr_faculty_baseline_generated' => 'Generated the faculty IPCR baseline',
        'ipcr_fiscal_year_created' => 'Created an IPCR fiscal year',
        'ipcr_framework_copied' => 'Copied an IPCR framework',
        'ipcr_rating_period_closed' => 'Closed an IPCR rating period',
        'ipcr_rating_period_reopened' => 'Reopened an IPCR rating period',
        'ipcr_rating_period_set_current' => 'Made an IPCR rating period the current one',
        'ipcr_rating_period_updated' => 'Updated an IPCR rating period',
        'issuance_released' => 'Released an official issuance',
        'issuance_supplement_released' => 'Released a supplement to an official issuance',
        'issuance_archived' => 'Archived an official issuance',
        'issuance_unarchived' => 'Restored an official issuance from the archive',
        'issuance_recipients_added' => 'Added recipients to an official issuance',
        'teacher_eval.release' => 'Released teacher evaluation results',
        'teacher_eval.release.signed' => 'Signed and released teacher evaluation results',
        'teacher_eval.delivery.resend' => 'Resent an evaluation release notice',
        'teacher_eval.period.campus_only' => 'Changed the campus-only rule of an evaluation period',
        'teacher_eval.remarks.approve' => 'Approved evaluation remarks',
        'teacher_eval.filing.file' => 'Filed an evaluation packet',
        'teacher_eval.filing.scan' => 'Uploaded a scanned evaluation packet',
        'teacher_eval.filing.scan_view' => 'Viewed a scanned evaluation packet',
        'teacher_eval.filing.packet_view' => 'Viewed an evaluation packet',
        'teacher_eval.conference.notes_view' => 'Viewed conference notes',
        'teacher_eval.report.own_packet' => 'Viewed their own evaluation packet',
        'teacher_eval.comment.hide' => 'Hid a student comment',
        'teacher_eval.comment.unhide' => 'Showed a hidden student comment',
        'class_record.character.signed' => 'Signed a character rating sheet',
        'teacher_eval.monitoring.late_grant' => 'Allowed a student a late teacher evaluation',
        'teacher_eval.monitoring.late_revoke' => 'Cancelled a student\'s late teacher evaluation window',
        'teacher_eval.late_submit' => 'Submitted a late teacher evaluation',
        'scm.packet.signoff' => 'Signed an SCM packet',
        'scm.packet.lock_override' => 'Locked an SCM packet without every sign-off',
        'scm.packet.check_override' => 'Marked an SCM packet checked without every subject teacher signature',
        'scm.adjustments.attendance' => 'Adjusted attendance in a student conduct record',
        'scm.adjustments.case.create' => 'Added a discipline case adjustment',
        'scm.adjustments.case.update' => 'Updated a discipline case adjustment',
        'scm.adjustments.case.delete' => 'Removed a discipline case adjustment',
        'scm.adjustments.character_cell' => 'Changed a character rating cell',
        'scm.adjustments.character_overall' => 'Changed an overall character rating',
        'scm.adjustments.character_trait' => 'Changed a character trait rating',
        'scm.adjustments.reasons' => 'Changed the reasons of an adjustment',
        'scm.adjustments.scholar' => "Changed a student's scholar status",
    ];

    /** Namespace segment (under App\Models) => module name shown to readers. */
    public const MODULES = [
        'Administration' => 'Administration', 'ALP' => 'ALP', 'AMS' => 'Academic Monitoring', 'Atlas' => 'Atlas',
        'CID' => 'Curriculum & Instruction', 'ClassRecord' => 'Class Records', 'Discipline' => 'Discipline',
        'FacultyLoading' => 'Faculty Loading', 'HomeroomAttendance' => 'Homeroom Attendance', 'HR' => 'HR & Attendance',
        'IPCRV2' => 'IPCR', 'Learn' => 'Learning', 'LostFound' => 'Lost & Found', 'Meetings' => 'Meetings',
        'OPCR' => 'OPCR', 'Payroll' => 'Payroll', 'Planning' => 'Planning', 'PPMP' => 'PPMP', 'Procurement' => 'Procurement',
        'Property' => 'Property', 'Quiz' => 'Quizzes', 'Registrar' => 'Registrar', 'ResidenceHall' => 'Residence Hall',
        'SALN' => 'SALN', 'ScienceLab' => 'Science Laboratory', 'SCM' => 'Student Conduct & Monitoring',
        'Sos' => 'Service Requests', 'StudentAttendance' => 'Student Attendance', 'StudentClearance' => 'Student Clearance',
        'Supply' => 'Supply', 'TeacherEvaluation' => 'Teacher Evaluation', 'WorkSubstitution' => 'Work Substitution',
    ];

    /** Action-code prefix => module, for rows written by AuditLogger::log() with no model. */
    public const ACTION_MODULES = [
        'rbac' => 'Access Control', 'admin' => 'Administration', 'teacher_eval' => 'Teacher Evaluation',
        'scm' => 'Student Conduct & Monitoring', 'ipcr' => 'IPCR', 'committee' => 'Committees',
        'issuance' => 'Official Issuances', 'mfa' => 'Multi-factor sign-in', 'report' => 'Reports', 'login' => 'Sign in', 'logout' => 'Sign in',
    ];

    private const LABEL_OVERRIDES = [
        'User' => 'user account', 'DtrRecord' => 'daily time record', 'ITJobRequest' => 'IT job request',
        'WorkDistributionPlan' => 'work distribution plan', 'ClassRecordIlaDate' => 'ILA date',
    ];

    private const NAME_COLUMNS = ['name', 'full_name', 'title', 'subject', 'reference_no', 'control_no', 'code', 'label'];

    /**
     * @param  Collection<int,AuditLog>  $logs
     * @return array<int,array<string,mixed>>
     */
    public function presentMany(Collection $logs): array
    {
        $targets = $this->resolveTargets($logs);

        return $logs->map(fn (AuditLog $log) => $this->present($log, $targets["{$log->auditable_type}|{$log->auditable_id}"] ?? null))->all();
    }

    public function present(AuditLog $log, ?string $targetName = null): array
    {
        $category = self::categoryOf($log->action);
        $noun = $this->modelLabel($log->auditable_type);
        $actor = $log->user?->name;
        $changes = $this->changes($log);
        $target = $targetName ?: ($log->auditable_id ? "#{$log->auditable_id}" : null);
        $what = self::describe($log->action, $noun, $target);
        $when = Carbon::parse($log->created_at)->timezone(config('app.timezone'));

        return [
            'id'         => $log->id,
            'when'       => $when->format('M j, Y · g:i A'),
            'when_iso'   => $when->toIso8601String(),
            'day'        => $when->isToday() ? 'Today' : ($when->isYesterday() ? 'Yesterday' : $when->format('F j, Y')),
            'actor'      => $actor ?? 'The system',
            'impersonator' => $log->impersonator?->name,
            'is_system'  => $log->user_id === null,
            'what'       => $what,
            'sentence'   => ($actor ?? 'The system').' '.lcfirst($what),
            'category'   => $category,
            'category_label' => self::CATEGORIES[$category]['label'] ?? 'Other',
            'color'      => self::CATEGORIES[$category]['color'] ?? 'slate',
            'module'     => $this->moduleOf($log),
            'target'     => ['type' => $noun, 'name' => $targetName, 'id' => $log->auditable_id],
            'changes'    => $changes['rows'],
            'changes_more' => $changes['more'],
            'changes_kind' => $changes['kind'],
            'technical'  => [
                'code'  => $log->action,
                'model' => $log->auditable_type,
                'ip'    => $log->ip_address,
                'device' => self::device($log->user_agent),
                'url'   => $log->url,
            ],
        ];
    }

    public static function categoryOf(string $action): string
    {
        foreach (self::CATEGORIES as $key => $cat) {
            if (preg_match('/'.str_replace('/', '\/', $cat['pattern']).'/i', $action)) {
                return $key;
            }
        }

        return 'other';
    }

    /** "Approved a leave application: Juan Dela Cruz" */
    public static function describe(string $action, string $noun, ?string $target): string
    {
        $tail = $target ? ": {$target}" : '';
        $base = match ($action) {
            'add', 'create' => 'Added a '.$noun,
            'edit', 'update' => 'Changed a '.$noun,
            'delete' => 'Deleted a '.$noun,
            'approve' => 'Approved a '.$noun,
            'decline' => 'Declined a '.$noun,
            default => self::PHRASES[$action] ?? self::humanise($action, $noun),
        };

        // Fixed phrases already name the thing; only append the record when we have one.
        return $base.(in_array($action, ['login', 'logout'], true) ? '' : $tail);
    }

    /** "teacher_eval.period.release" => "Teacher eval period release" (last resort for unknown codes). */
    public static function humanise(string $action, string $noun = ''): string
    {
        $parts = preg_split('/[._:]+/', $action) ?: [$action];
        $text = trim(str_replace('_', ' ', implode(' ', $parts)));

        return ucfirst($text !== '' ? $text : 'Activity').($noun && $noun !== 'record' ? " ({$noun})" : '');
    }

    /** Reader-friendly model name: ITJobRequest => "IT job request". */
    public function modelLabel(?string $type): string
    {
        if (! $type) {
            return 'record';
        }
        $base = class_basename($type);
        if (isset(self::LABEL_OVERRIDES[$base])) {
            return self::LABEL_OVERRIDES[$base];
        }
        $words = preg_split('/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $base) ?: [$base];

        return implode(' ', array_map(fn ($w) => strtoupper($w) === $w && strlen($w) > 1 ? $w : strtolower($w), $words));
    }

    public function moduleOf(AuditLog $log): string
    {
        if ($log->auditable_type && preg_match('/^App\\\\Models\\\\([^\\\\]+)\\\\/', $log->auditable_type, $m)) {
            return self::MODULES[$m[1]] ?? $m[1];
        }
        $prefix = preg_split('/[._]/', $log->action)[0] ?? '';

        return self::ACTION_MODULES[$prefix] ?? 'General';
    }

    /**
     * @return array{rows:array<int,array{field:string,before:?string,after:?string}>,more:int,kind:string}
     */
    public function changes(AuditLog $log, int $limit = 12): array
    {
        $old = (array) ($log->old_values ?? []);
        $new = (array) ($log->new_values ?? []);
        $kind = $log->old_values && $log->new_values ? 'changed' : ($log->new_values ? 'added' : ($log->old_values ? 'removed' : 'none'));

        $keys = array_values(array_diff(array_unique(array_merge(array_keys($old), array_keys($new))), self::NOISE_FIELDS));
        $rows = [];
        foreach ($keys as $key) {
            $before = array_key_exists($key, $old) ? $old[$key] : null;
            $after = array_key_exists($key, $new) ? $new[$key] : null;
            if ($kind === 'changed' && $before === $after) {
                continue;
            }
            if ($kind !== 'changed' && ($before ?? $after) === null) {
                continue; // nothing was set — empty fields only add clutter
            }
            $rows[] = [
                'field'  => self::fieldLabel($key),
                'before' => $kind === 'added' ? null : self::value($key, $before),
                'after'  => $kind === 'removed' ? null : self::value($key, $after),
            ];
        }

        return ['rows' => array_slice($rows, 0, $limit), 'more' => max(0, count($rows) - $limit), 'kind' => $kind];
    }

    public static function fieldLabel(string $key): string
    {
        // Setting keys contain dots, so index the array directly rather than via a dotted config path.
        if ($label = (config('system-settings.settings')[$key]['label'] ?? null)) {
            return $label;
        }
        $key = preg_replace('/_id$/', '', $key);

        return ucfirst(trim(str_replace('_', ' ', $key)));
    }

    public static function value(string $key, mixed $value): ?string
    {
        if (in_array(strtolower($key), self::SENSITIVE_FIELDS, true)) {
            return '(hidden)';
        }
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $value = (string) $value;
        if (preg_match('/^App\\\\Models\\\\/', $value)) {
            return ucfirst((new self)->modelLabel($value));
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $value)) {
            return Carbon::parse($value)->format('M j, Y g:i A');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return Carbon::parse($value)->format('M j, Y');
        }

        return mb_strlen($value) > 160 ? mb_substr($value, 0, 157).'…' : $value;
    }

    /** "Chrome on Windows" from a raw user-agent string. */
    public static function device(?string $ua): ?string
    {
        if (! $ua) {
            return null;
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => null,
        };
        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return $browser && $os ? "{$browser} on {$os}" : ($browser ?? $os ?? mb_substr($ua, 0, 60));
    }

    /**
     * One query per model type for the whole page — never one per row.
     *
     * @return array<string,string> "type|id" => display name
     */
    private function resolveTargets(Collection $logs): array
    {
        $names = [];
        $logs->filter(fn ($l) => $l->auditable_type && $l->auditable_id)
            ->groupBy('auditable_type')
            ->each(function (Collection $group, string $type) use (&$names) {
                if (! class_exists($type) || ! is_subclass_of($type, Model::class)) {
                    return;
                }
                try {
                    $model = new $type;
                    $columns = array_values(array_filter(
                        self::NAME_COLUMNS,
                        fn ($c) => \Illuminate\Support\Facades\Schema::hasColumn($model->getTable(), $c)
                    ));
                    if (! $columns) {
                        return;
                    }
                    $rows = $type::query()->whereIn($model->getKeyName(), $group->pluck('auditable_id')->unique()->all())
                        ->get(array_merge([$model->getKeyName()], $columns));
                    foreach ($rows as $row) {
                        foreach ($columns as $c) {
                            if (filled($row->{$c})) {
                                $names["{$type}|{$row->getKey()}"] = mb_substr((string) $row->{$c}, 0, 80);
                                break;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // A model we cannot look up just falls back to "#id".
                }
            });

        return $names;
    }
}
