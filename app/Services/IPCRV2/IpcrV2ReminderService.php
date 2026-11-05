<?php

namespace App\Services\IPCRV2;

use App\Models\Division;
use App\Models\IPCRV2\IpcrV2ProgressReport;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Daily reminders and escalation for IPCR V2 progress reports. Each stage is sent at most once per record and cycle
 * (ipcr_v2_reminder_log), in-app only:
 *   ratee_due      the report is due (cycle ended, still inside the grace days)       → employee
 *   ratee_overdue  the report is overdue                                              → employee
 *   rater_overdue  the report is overdue                                              → immediate supervisor
 *   escalated      still missing ESCALATE_AFTER_DAYS after the cycle ended            → Division Chief
 *   rater_review   a submitted report has waited REVIEW_AFTER_DAYS for the supervisor → immediate supervisor
 */
class IpcrV2ReminderService
{
    public const ESCALATE_AFTER_DAYS = 14;
    public const REVIEW_AFTER_DAYS   = 5;
    /** Cycles that ended longer ago than this are still shown as overdue in monitoring but no longer nagged (avoids a flood on first run). */
    public const MAX_CYCLE_AGE_DAYS  = 30;

    public const REQUEST_TYPE = 'IPCR Progress Reminder';

    public function __construct(
        private IpcrV2ProgressReportService $reports,
        private IPCRWorkflowService $chain,
    ) {}

    /**
     * @return array{sent: array<string, int>, lines: array<int, string>}
     */
    public function run(?Carbon $today = null, bool $dryRun = false): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $sent  = array_fill_keys(['ratee_due', 'ratee_overdue', 'rater_overdue', 'escalated', 'rater_review'], 0);
        $lines = [];

        $records = IpcrV2Record::with(['user', 'period', 'progressReports'])
            ->where('status', IpcrV2WorkflowService::STATUS_TARGETS_APPROVED)
            ->whereHas('period', fn ($q) => $q->where('status', 'open')->where('progress_cadence', '<>', 'off'))
            ->get();

        foreach ($records as $record) {
            $employee = $record->user;
            if (! $employee) {
                continue;
            }

            $supervisor = $this->chain->immediateSupervisorFor($employee);
            $chiefId    = Division::where('id', $employee->division_id)->value('division_chief_id');
            $chief      = $chiefId && $chiefId !== $employee->id && $chiefId !== $supervisor?->id ? User::find($chiefId) : null;

            foreach ($this->reports->cycles($record, $record->progressReports->keyBy('cycle_key'), $today) as $cycle) {
                $end  = Carbon::parse($cycle['end']);
                if ($end->lt($today->copy()->subDays(self::MAX_CYCLE_AGE_DAYS))) {
                    continue;
                }
                $mine = route('my-accomplishments.index');
                $show = route('ipcr-v2-monitoring.show', $record->id);

                if ($cycle['state'] === IpcrV2ProgressReportService::STATE_DUE) {
                    $this->send($record, $cycle, 'ratee_due', $employee, "Your {$cycle['label']} progress report is due", $mine, $sent, $lines, $dryRun);
                }

                if ($cycle['state'] === IpcrV2ProgressReportService::STATE_OVERDUE) {
                    $this->send($record, $cycle, 'ratee_overdue', $employee, "Your {$cycle['label']} progress report is overdue", $mine, $sent, $lines, $dryRun);
                    if ($supervisor) {
                        $this->send($record, $cycle, 'rater_overdue', $supervisor, "{$employee->name} has not submitted the {$cycle['label']} progress report", $show, $sent, $lines, $dryRun);
                    }
                    if ($chief && $today->gte($end->copy()->addDays(self::ESCALATE_AFTER_DAYS))) {
                        $this->send($record, $cycle, 'escalated', $chief, "{$employee->name}: {$cycle['label']} progress report still missing", $show, $sent, $lines, $dryRun);
                    }
                }

                /** @var IpcrV2ProgressReport|null $report */
                $report = $cycle['report'];
                if ($report && $report->status === IpcrV2ProgressReport::STATUS_SUBMITTED && $supervisor
                    && $report->submitted_at && $report->submitted_at->copy()->startOfDay()->addDays(self::REVIEW_AFTER_DAYS)->lte($today)) {
                    $this->send($record, $cycle, 'rater_review', $supervisor, "{$employee->name}'s {$cycle['label']} progress report is waiting for your review", $show, $sent, $lines, $dryRun);
                }
            }
        }

        return ['sent' => $sent, 'lines' => $lines];
    }

    private function send(IpcrV2Record $record, array $cycle, string $stage, User $to, string $message, string $url, array &$sent, array &$lines, bool $dryRun): void
    {
        $already = DB::table('ipcr_v2_reminder_log')
            ->where(['ipcr_v2_id' => $record->id, 'cycle_key' => $cycle['key'], 'stage' => $stage])->exists();
        if ($already) {
            return;
        }

        $lines[] = "[{$stage}] {$to->name}: {$message}";
        $sent[$stage]++;
        if ($dryRun) {
            return;
        }

        // The unique key is the real guard if two runs overlap.
        $inserted = DB::table('ipcr_v2_reminder_log')->insertOrIgnore([
            'ipcr_v2_id' => $record->id, 'cycle_key' => $cycle['key'], 'stage' => $stage,
            'recipient_id' => $to->id, 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! $inserted) {
            $sent[$stage]--;
            array_pop($lines);

            return;
        }

        NotificationService::notifyUser($to, self::REQUEST_TYPE, $record->period?->label ?? "IPCR V2 #{$record->id}", $message, $url, null);
    }
}
