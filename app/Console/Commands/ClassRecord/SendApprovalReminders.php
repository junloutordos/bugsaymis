<?php

namespace App\Console\Commands\ClassRecord;

use App\Mail\ClassRecord\ClassRecordApprovalDigestMail;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalNotifier;
use App\Services\ClassRecord\QuarterApprovalService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use App\Support\NotifyMail;

class SendApprovalReminders extends Command
{
    public const TEACHER_EVERY_DAYS = 3;
    public const APPROVER_AFTER_DAYS = 2;
    public const APPROVER_EVERY_DAYS = 2;
    public const ESCALATE_EVERY_DAYS = 3;     // once overdue (5 days), reminders repeat on this cadence

    public const LAST_RUN_CACHE_KEY = 'class-records.reminders.last-run';

    protected $signature = 'class-records:send-approval-reminders';

    protected $description = 'Remind teachers to submit finished quarters, remind approvers of waiting approvals, and escalate approvals overdue by five days.';

    public function handle(QuarterApprovalService $svc, QuarterApprovalNotifier $notifier): int
    {
        $this->remindTeachers($svc);
        $this->remindApprovers($svc, $notifier);

        Cache::forever(self::LAST_RUN_CACHE_KEY, now()->toISOString());

        return self::SUCCESS;
    }

    /** One bell per teacher per ended quarter, listing how many of their records still need submitting. */
    private function remindTeachers(QuarterApprovalService $svc): void
    {
        $schoolYear = SchoolYear::where('is_current', true)->first();
        if (! $schoolYear) {
            return;
        }

        $ended = SchoolYearQuarter::where('school_year_id', $schoolYear->id)
            ->whereNotNull('end_date')->whereDate('end_date', '<=', now()->toDateString())
            ->pluck('quarter');
        if ($ended->isEmpty()) {
            return;
        }

        $records = ClassRecord::active()->where('school_year_id', $schoolYear->id)->with('coTeachers')->get();
        $states = $svc->stateMap($records);

        foreach ($ended as $quarter) {
            $perTeacher = [];
            foreach ($records as $record) {
                if (! in_array($states[$record->id][$quarter] ?? 'draft', ['draft', 'returned', 'reopened'], true)) {
                    continue;
                }
                foreach ($record->allTeacherIds() as $teacherId) {
                    $perTeacher[$teacherId] = ($perTeacher[$teacherId] ?? 0) + 1;
                }
            }

            foreach ($perTeacher as $teacherId => $count) {
                $key = "class-records.remind.teacher.{$teacherId}.{$schoolYear->id}.{$quarter}";
                $last = Cache::get($key);
                if ($last && Carbon::parse($last)->gt(now()->subDays(self::TEACHER_EVERY_DAYS))) {
                    continue;
                }
                $teacher = User::find($teacherId);
                if (! $teacher || $teacher->status === 'inactive') {
                    continue;
                }
                NotificationService::notifyUser(
                    $teacher, 'Class Record', "Quarter {$quarter} class records", 'Submission reminder',
                    route('class-records.page.index'),
                    "{$count} class record".($count === 1 ? '' : 's')." still need Quarter {$quarter} submitted for approval.",
                );
                Cache::put($key, now()->toISOString(), now()->addDays(30));
            }
        }
    }

    private function remindApprovers(QuarterApprovalService $svc, QuarterApprovalNotifier $notifier): void
    {
        $digest = [];      // userId => [items]
        $overdueDigest = []; // userId => [items]  (CID Chief + ACIDAA escalation)

        foreach (Approval::open()->with('classRecord')->get() as $a) {
            if ($svc->stageEnteredAt($a)->gt(now()->subDays(self::APPROVER_AFTER_DAYS))) {
                continue;
            }
            $overdue = $svc->isOverdue($a);
            $interval = $overdue ? self::ESCALATE_EVERY_DAYS : self::APPROVER_EVERY_DAYS;
            if ($a->last_reminded_at && $a->last_reminded_at->gt(now()->subDays($interval))) {
                continue;
            }

            $item = [
                'label' => "{$a->classRecord->subject_name} — {$a->classRecord->year_level_section} · Q{$a->quarter}".($a->type === Approval::TYPE_UNLOCK ? ' (unlock request)' : ''),
                'waiting_days' => (int) $svc->stageEnteredAt($a)->diffInDays(now()),
                'url' => route('approvals.inbox'),
            ];
            foreach ($notifier->nextApprovers($a) as $approver) {
                $digest[$approver->id][] = $item;
            }
            if ($overdue) {
                $escalate = User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))->where('status', '<>', 'inactive')->get();
                if ($acidaa = app(\App\Services\ClassRecord\ClassRecordSignoffService::class)->acidaaFor($a->classRecord)) {
                    $escalate->push($acidaa);
                }
                foreach ($escalate->unique('id') as $person) {
                    $overdueDigest[$person->id][] = $item;
                }
            }

            $a->update(['last_reminded_at' => now(), 'reminder_count' => $a->reminder_count + 1]);
        }

        foreach ($digest as $userId => $items) {
            $this->sendDigest($userId, $items, false);
        }
        foreach ($overdueDigest as $userId => $items) {
            $this->sendDigest($userId, $items, true);
        }
    }

    private function sendDigest(int $userId, array $items, bool $overdue): void
    {
        $user = User::find($userId);
        if (! $user || $user->status === 'inactive') {
            return;
        }
        $n = count($items);
        NotificationService::notifyUser(
            $user, 'Class Record', "{$n} class record approval".($n === 1 ? '' : 's'),
            $overdue ? "OVERDUE — {$n} waiting" : "{$n} waiting for you",
            route('approvals.inbox'),
        );
        NotifyMail::to($user, 'academic')->queue(new ClassRecordApprovalDigestMail($user, $items, $overdue));
    }
}
