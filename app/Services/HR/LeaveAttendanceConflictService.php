<?php

namespace App\Services\HR;

use App\Mail\LeaveAttendanceConflictMail;
use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveAttendanceConflict;
use App\Models\User;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Finds approved leave days on which the employee nevertheless has DTR punches (biometric, online or
 * WFH). The DTR keeps such a day as `on_leave` and the credits stay deducted, so HR has to decide:
 * the leave stands (dismiss) or the date is dropped from it and its credits go back (cancel).
 * Nothing is cancelled automatically.
 */
class LeaveAttendanceConflictService
{
    private const SLOTS = ['time_in_am', 'time_out_am', 'time_in_pm', 'time_out_pm'];

    public function __construct(
        private LeaveCancellationService $cancellation,
        private LeavePartialCancellationService $partial,
    ) {}

    /**
     * Refresh the conflict list from the DTR: open new conflicts, update open ones, clear ones that
     * no longer hold. Dismissed conflicts are left alone.
     *
     * @return array{opened: int, cleared: int}
     */
    public function scan(?Carbon $today = null): array
    {
        $today ??= today();

        $records = DtrRecord::query()
            ->whereNotNull('leave_application_id')
            ->whereDate('work_date', '<=', $today->toDateString())
            ->where(function ($q) {
                foreach (self::SLOTS as $slot) {
                    $q->orWhereNotNull($slot);
                }
            })
            ->with('leaveApplication')
            ->get();

        $found  = [];
        $opened = 0;

        foreach ($records as $record) {
            $leave = $record->leaveApplication;
            $date  = $record->work_date->toDateString();

            if (! $leave || $leave->status !== 'approved' || ! $leave->coversDate($date)) {
                continue;
            }

            $punches = $this->punchesOf($record);
            if (! $this->contradictsLeave($leave, $date, $punches)) {
                continue;
            }

            $found[$leave->id . '|' . $date] = true;

            $conflict = LeaveAttendanceConflict::where('leave_application_id', $leave->id)->where('work_date', $date)->first();

            if (! $conflict) {
                LeaveAttendanceConflict::create([
                    'leave_application_id' => $leave->id, 'user_id' => $leave->user_id,
                    'work_date' => $date, 'punches' => $punches, 'status' => 'open', 'detected_at' => now(),
                ]);
                $opened++;
            } elseif ($conflict->status === 'open') {
                $conflict->update(['punches' => $punches]);
            } elseif ($conflict->status === 'cleared') {
                $conflict->update(['punches' => $punches, 'status' => 'open', 'detected_at' => now(), 'notified_at' => null,
                    'resolved_by' => null, 'resolved_at' => null, 'remarks' => null]);
                $opened++;
            }
        }

        $cleared = 0;
        foreach (LeaveAttendanceConflict::open()->get() as $conflict) {
            if (! isset($found[$conflict->leave_application_id . '|' . $conflict->work_date->toDateString()])) {
                $conflict->update(['status' => 'cleared', 'resolved_at' => now(), 'remarks' => 'No longer applies: the leave or the punches changed.']);
                $cleared++;
            }
        }

        return ['opened' => $opened, 'cleared' => $cleared];
    }

    /** @return array<string,string> slot => H:i:s for the DTR times present on the record */
    public function punchesOf(DtrRecord $record): array
    {
        $out = [];
        foreach (self::SLOTS as $slot) {
            if ($record->{$slot}) {
                $out[$slot] = Carbon::parse($record->{$slot})->format('H:i:s');
            }
        }

        return $out;
    }

    /**
     * Whether these punches contradict the leave on that date. A weekend carries no leave day, so it
     * never does. A single-date leave of less than one day (legacy imports) does not record which half
     * it covers, so only a day worked in both halves contradicts it; the rest are whole days.
     *
     * @param  array<string,string>  $punches
     */
    public function contradictsLeave(LeaveApplication $leave, string $date, array $punches): bool
    {
        if ($punches === [] || Carbon::parse($date)->isWeekend()) {
            return false;
        }

        $isHalfDay = count($leave->leaveDates()) === 1 && (float) $leave->days_applied > 0 && (float) $leave->days_applied < 1;
        if (! $isHalfDay) {
            return true;
        }

        $am = isset($punches['time_in_am']) || isset($punches['time_out_am']);
        $pm = isset($punches['time_in_pm']) || isset($punches['time_out_pm']);

        return $am && $pm;
    }

    /**
     * HR drops the conflicting dates from their leaves and gives the credits back.
     *
     * @param  array<int,int>  $ids
     * @return array{cancelled: int, restored_days: float, skipped: array<int,string>}
     */
    public function cancelDates(array $ids, User $actor, ?string $remarks): array
    {
        $conflicts = LeaveAttendanceConflict::open()->whereIn('id', $ids)->get()->groupBy('leave_application_id');

        $cancelled = 0;
        $skipped   = [];
        $restored  = 0.0;

        foreach ($conflicts as $leaveId => $rows) {
            /** @var LeaveApplication|null $leave */
            $leave = LeaveApplication::with('user')->find($leaveId);
            $name  = $leave?->user?->name ?? 'Employee';
            $dates = $rows->map(fn ($r) => $r->work_date->toDateString())->sort()->values()->all();

            if (! $leave || $leave->status !== 'approved') {
                $skipped[] = "{$name}: the leave is no longer approved.";
                continue;
            }

            $locked = DtrRecord::where('user_id', $leave->user_id)->whereIn('work_date', $dates)->where('is_locked', true)->count();
            if ($locked > 0) {
                $skipped[] = "{$name}: {$locked} DTR day(s) are locked. Unlock them first.";
                continue;
            }

            $deductedBefore = (float) $leave->days_deducted;
            $reason = 'DTR punches found on approved leave date(s): ' . implode(', ', $dates) . '.';

            try {
                $remaining = array_values(array_diff($leave->leaveDates(), $dates));
                if ($remaining === [] || LeavePartialCancellationService::daysFor($remaining) <= 0) {
                    $this->cancellation->cancelWhole($leave, $actor, $reason, $remarks);
                    $restored += $deductedBefore;
                } else {
                    $selection = $this->partial->normaliseSelection($leave, $dates);
                    $result    = $this->partial->apply($leave, $selection ?? $dates, $actor, $reason, $remarks);
                    $restored += $result['restored'];
                }
            } catch (ValidationException $e) {
                $skipped[] = "{$name}: " . collect($e->errors())->flatten()->first();
                continue;
            }

            foreach ($rows as $row) {
                $row->update(['status' => 'cancelled', 'resolved_by' => $actor->id, 'resolved_at' => now(), 'remarks' => $remarks]);
            }
            $cancelled += $rows->count();

            $this->notifyEmployeeCancelled($leave->fresh(['user', 'leaveType']), $dates);
        }

        return ['cancelled' => $cancelled, 'restored_days' => round($restored, 2), 'skipped' => $skipped];
    }

    /** HR says the leave stands for these days. */
    public function dismiss(array $ids, User $actor, ?string $remarks): int
    {
        return LeaveAttendanceConflict::open()->whereIn('id', $ids)->update([
            'status' => 'dismissed', 'resolved_by' => $actor->id, 'resolved_at' => now(), 'remarks' => $remarks, 'updated_at' => now(),
        ]);
    }

    /**
     * Email the employee and their Division Chief once about conflicts they have not been told of.
     * Only conflicts opened in the last 14 days are announced, so a first run over old data stays quiet.
     */
    public function notifyNew(): int
    {
        $fresh = LeaveAttendanceConflict::open()
            ->whereNull('notified_at')
            ->where('detected_at', '>=', now()->subDays(14))
            ->with(['leaveApplication.leaveType', 'user'])
            ->get()
            ->groupBy('leave_application_id');

        $sent = 0;
        foreach ($fresh as $rows) {
            $leave = $rows->first()->leaveApplication;
            $user  = $rows->first()->user;
            if (! $leave || ! $user) {
                continue;
            }

            $dates = $rows->map(fn ($r) => $r->work_date->toDateString())->sort()->values()->all();

            $this->send($user, new LeaveAttendanceConflictMail('employee', $leave, $user, $dates, route('hr.leave.show', $leave)));
            NotificationService::notifyUser($user, 'Leave Application', $leave->control_no, 'DTR Punches on Leave Date', route('hr.leave.show', $leave));

            $chief = $this->divisionChiefOf($user);
            if ($chief) {
                $this->send($chief, new LeaveAttendanceConflictMail('chief', $leave, $user, $dates, route('hr.leave.show', $leave)));
                NotificationService::notifyUser($chief, 'Leave Application', $leave->control_no, 'DTR Punches on Leave Date', route('hr.leave.show', $leave));
            }

            LeaveAttendanceConflict::whereIn('id', $rows->pluck('id'))->update(['notified_at' => now()]);
            $sent++;
        }

        return $sent;
    }

    private function notifyEmployeeCancelled(LeaveApplication $leave, array $dates): void
    {
        $user = $leave->user;
        if (! $user) {
            return;
        }

        $this->send($user, new LeaveAttendanceConflictMail('cancelled', $leave, $user, $dates, route('hr.leave.show', $leave)));
        NotificationService::notifyUser($user, 'Leave Application', $leave->control_no, 'Leave Dates Cancelled', route('hr.leave.show', $leave));
    }

    private function send(User $to, LeaveAttendanceConflictMail $mail): void
    {
        if (empty($to->email)) {
            return;
        }

        try {
            Mail::to($to->email)->send($mail);
        } catch (\Throwable $e) {
            logger()->error('Failed to email a leave/DTR conflict notice', ['user_id' => $to->id, 'error' => $e->getMessage()]);
        }
    }

    private function divisionChiefOf(User $employee): ?User
    {
        if (! $employee->division_id) {
            return null;
        }

        $chiefId = Division::where('id', $employee->division_id)->value('division_chief_id');
        if (! $chiefId || (int) $chiefId === (int) $employee->id) {
            return null;
        }

        $chief = User::find($chiefId);

        return ($chief && $chief->status !== 'inactive') ? $chief : null;
    }
}
