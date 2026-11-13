<?php

namespace App\Services\HR;

use App\Mail\SubjectAttendanceReminderMail;
use App\Models\HR\DtrSubmissionReminder;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * Reminders to employees who have not submitted their DTR period (2 days before due, on the due date, then every
 * 3 days overdue) and a one-time escalation to the Division Chief / Academic Unit Head once 3 days overdue.
 * Every send is logged in dtr_submission_reminders, so re-running the command the same day sends nothing twice.
 */
class DtrSubmissionReminderService
{
    public function __construct(private DtrSubmissionMonitor $monitor, private IPCRWorkflowService $workflow, private DtrSubmissionService $svc) {}

    /** @return array{sent: array<string,int>, lines: list<string>} */
    public function run(?Carbon $asOf = null, bool $dry = false): array
    {
        $asOf = ($asOf ?? now())->copy();
        $employees = $this->employees();
        $out = ['sent' => [], 'lines' => []];

        $rows = $this->monitor->rowsFor($employees, null, $asOf);

        foreach ($rows as $row) {
            if (! in_array($row['state'], ['due', 'overdue'], true)) {
                continue;
            }
            $u = $employees->firstWhere('id', $row['user_id']);
            $periodEnd = Carbon::parse($row['period_to']);
            $label = Carbon::parse($row['period_from'])->format('M j') . ' – ' . $periodEnd->format('M j, Y');
            $due = Carbon::parse($row['due_date']);

            if ($row['state'] === 'overdue') {
                $n = intdiv($row['days_overdue'] - 1, 3);
                $this->send($out, $dry, $u, $u, "overdue_{$n}", $periodEnd, 'DTR submission overdue',
                    "Your DTR for {$label} was due on {$due->format('F j, Y')} and is {$row['days_overdue']} day(s) overdue. Please submit it now.",
                    route('hr.my-dtr.index'));

                if ($row['days_overdue'] >= 3) {
                    foreach ($this->escalationRecipients($u) as $to) {
                        $this->send($out, $dry, $to, $u, 'escalate', $periodEnd, 'DTR not submitted',
                            "{$u->name} has not submitted their DTR for {$label}. It is {$row['days_overdue']} day(s) overdue.",
                            route('hr.dtr-submissions.index'));
                    }
                }
                continue;
            }

            $daysLeft = (int) $asOf->copy()->startOfDay()->diffInDays($due, false);
            $stage = match ($daysLeft) { 2 => 'due_minus_2', 0 => 'due_today', default => null };
            if ($stage) {
                $when = $daysLeft === 0 ? 'today' : 'in 2 days';
                $this->send($out, $dry, $u, $u, $stage, $periodEnd, 'DTR submission due',
                    "Your DTR for {$label} is due {$when} ({$due->format('F j, Y')}).", route('hr.my-dtr.index'));
            }
        }

        $this->nudgeStalledPrinted($out, $dry, $employees, $rows);

        return $out;
    }

    /**
     * Nudges whoever holds a printed DTR that is past its Document Tracking due date (once per day), and tells HR once
     * per document when it has been stalled 3+ days.
     *
     * @param  array{sent: array<string,int>, lines: list<string>}  $out
     */
    private function nudgeStalledPrinted(array &$out, bool $dry, $employees, $rows): void
    {
        $hrUsers = null;
        $today = now()->format('Ymd');

        foreach ($rows as $row) {
            $stalled = (int) ($row['printed_stalled_days'] ?? 0);
            if ($stalled < 1 || ! in_array($row['printed_stage'], ['with_unit_head', 'with_division_chief', 'with_ocd', 'at_hr'], true)) {
                continue;
            }
            $u = $employees->firstWhere('id', $row['user_id']);
            $docId = $row['printed_document_id'];
            $periodEnd = Carbon::parse($row['period_to']);
            $url = route('document-tracking.show', $docId);
            $label = $u->name . ($row['last_from'] ? ', ' . Carbon::parse($row['last_from'])->format('M j') . ' – ' . Carbon::parse($row['last_to'])->format('M j, Y') : '');

            $holders = \App\Models\DocumentRouting::where('document_id', $docId)->whereIn('status', ['Pending', 'Received'])->with('receiver')->get()
                ->pluck('receiver')->filter(fn ($r) => $r && $r->status !== 'inactive');
            foreach ($holders as $holder) {
                $this->send($out, $dry, $holder, $u, "printed_stall_{$docId}_{$today}", $periodEnd, 'DTR waiting for your action',
                    "The DTR of {$label} has been waiting on you for {$stalled} day(s).", $url, 'printed_stall');
            }

            if ($stalled >= 3) {
                $hrUsers ??= User::havingRole('HR')->where('status', '<>', 'inactive')->get();
                foreach ($hrUsers as $hr) {
                    $this->send($out, $dry, $hr, $u, "printed_stall_hr_{$docId}", $periodEnd, 'DTR stalled in Document Tracking',
                        "The DTR of {$label} has been stalled for {$stalled} day(s)" . ($row['printed_holder'] ? " with {$row['printed_holder']}." : '.'), $url, 'printed_stall_hr');
                }
            }
        }
    }

    /** HR nudge for one employee; limited to once per day. Returns false when already reminded today or nothing is due. */
    public function remindOne(User $employee, ?\Carbon\Carbon $asOf = null): bool
    {
        $row = $this->monitor->rowsFor(collect([$employee]), null, $asOf)->first();
        if (! $row || in_array($row['state'], ['submitted', 'approved', 'locked'], true)) {
            return false;
        }
        $periodEnd = Carbon::parse($row['period_to']);
        $label = Carbon::parse($row['period_from'])->format('M j') . ' – ' . $periodEnd->format('M j, Y');
        $out = ['sent' => [], 'lines' => []];
        $this->send($out, false, $employee, $employee, 'manual_' . ($asOf ?? now())->format('Ymd'), $periodEnd, 'DTR submission reminder',
            "HR reminds you to submit your DTR for {$label} (due {$row['due_date']}).", route('hr.my-dtr.index'));

        return array_sum($out['sent']) > 0;
    }

    /** Employees in the four required categories, with what the escalation lookup needs. */
    public function employees()
    {
        return User::employees()->where('status', 'active')
            ->whereIn('emp_category', array_merge(DtrSubmissionService::PLANTILLA, DtrSubmissionService::NON_PLANTILLA))
            ->with('division.divisionchief')->orderBy('name')->get();
    }

    /** @return list<User> */
    private function escalationRecipients(User $u): array
    {
        $to = [];
        $chief = $u->division?->divisionchief;
        if ($chief && $chief->status !== 'inactive' && $chief->id !== $u->id) {
            $to[] = $chief;
        }
        if (in_array($u->emp_category, DtrSubmissionService::TEACHING, true)) {
            $head = $this->workflow->academicUnitHeadFor($u);
            if ($head && $head->status !== 'inactive' && $this->headsAUnit($head) && $head->id !== $u->id && ! in_array($head->id, array_map(fn ($x) => $x->id, $to), true)) {
                $to[] = $head;
            }
        }

        return $to;
    }

    /** Only heads of a current-school-year unit can open the monitoring page, so only they are escalated to. */
    private function headsAUnit(User $head): bool
    {
        $syId = $this->syId ??= (\App\Models\FacultyLoading\SchoolYear::where('is_current', true)->value('id') ?: 0);

        return $this->unitHeads[$head->id] ??= $syId
            && \App\Models\FacultyLoading\AcademicUnit::active()->where('school_year_id', $syId)->where('head_user_id', $head->id)->exists();
    }

    private ?int $syId = null;

    /** @var array<int,bool> */
    private array $unitHeads = [];

    private function send(array &$out, bool $dry, User $to, User $employee, string $stage, Carbon $periodEnd, string $title, string $message, string $url, ?string $bucket = null): void
    {
        $logged = DtrSubmissionReminder::where(['user_id' => $employee->id, 'recipient_id' => $to->id, 'period_end' => $periodEnd->toDateString(), 'stage' => $stage])->exists();
        if ($logged) {
            return;
        }

        $out['lines'][] = ($dry ? '[dry] ' : '') . "{$stage}: {$employee->name} → {$to->name}";
        $out['sent'][$bucket ?? $stage] = ($out['sent'][$bucket ?? $stage] ?? 0) + 1;
        if ($dry) {
            return;
        }

        DtrSubmissionReminder::create([
            'user_id' => $employee->id, 'recipient_id' => $to->id, 'period_end' => $periodEnd->toDateString(), 'stage' => $stage, 'sent_at' => now(),
        ]);
        NotificationService::notifyUser($to, 'DTR Submission', $employee->name, $title, $url, $message);

        try {
            if ($to->email) {
                Mail::to($to->email)->queue(new SubjectAttendanceReminderMail($to->name, $title, $message, [], $url, 'Open'));
            }
        } catch (\Throwable $e) {
            logger()->warning('DTR submission reminder mail failed: ' . $e->getMessage());
        }
    }
}
