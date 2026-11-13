<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\DtrSubmission;
use App\Models\HR\DtrSubmissionSetting;
use App\Models\HR\Holiday;
use App\Models\User;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Period, coverage, due-date and lock rules for the per-period DTR penned-entry submission.
 * Plantilla submit a fixed calendar month; non-plantilla (COS) declare their own cut-off range.
 */
class DtrSubmissionService
{
    public const PLANTILLA = ['Plantilla Teaching', 'Plantilla Non-Teaching'];
    public const NON_PLANTILLA = ['COS Teaching', 'COS Non Teaching'];
    public const TEACHING = ['Plantilla Teaching', 'COS Teaching'];
    public const MAX_RANGE_DAYS = 31;

    /** @var array<string, DtrSubmissionSetting> */
    private array $settings = [];

    /** Holiday rows preloaded for bulk callers (the monitor); null = query on every call. */
    private ?Collection $holidayCache = null;

    /** @var array<int,?string>|null employee id => original_appointment_date, preloaded for bulk callers */
    private ?array $hireCache = null;

    /** @param iterable<int> $userIds */
    public function preloadHires(iterable $userIds): void
    {
        $ids = collect($userIds)->all();
        $this->hireCache = array_fill_keys($ids, null);
        foreach (DB::table('employee_profiles')->whereIn('user_id', $ids)->whereNull('deleted_at')->pluck('original_appointment_date', 'user_id') as $uid => $d) {
            $this->hireCache[$uid] = $d;
        }
    }

    public function flushHires(): void
    {
        $this->hireCache = null;
    }

    /** The day before an employee's first required day: `required_from`, or their appointment when that is later. */
    private function baseline(User $u, string $group): Carbon
    {
        $start = Carbon::parse($this->settings($group)->required_from)->startOfDay();
        $hire = $this->hireCache !== null
            ? ($this->hireCache[$u->id] ?? null)
            : DB::table('employee_profiles')->where('user_id', $u->id)->whereNull('deleted_at')->value('original_appointment_date');

        if ($hire) {
            $h = Carbon::parse($hire)->startOfDay();
            $h = $group === 'plantilla' ? $h->startOfMonth() : $h;
            if ($h->gt($start)) {
                $start = $h;
            }
        }

        return $start->subDay();
    }

    public function preloadHolidays(): void
    {
        $this->holidayCache = Holiday::where('is_active', true)->get();
    }

    public function flushHolidays(): void
    {
        $this->holidayCache = null;
    }

    public function groupFor(User $u): ?string
    {
        return match (true) {
            in_array($u->emp_category, self::PLANTILLA, true)     => 'plantilla',
            in_array($u->emp_category, self::NON_PLANTILLA, true) => 'non_plantilla',
            default                                               => null,
        };
    }

    public function settings(string $group): DtrSubmissionSetting
    {
        return $this->settings[$group] ??= DtrSubmissionSetting::forGroup($group);
    }

    /** Last day already covered by a submitted/approved period; the day before `required_from` when none. */
    public function coveredThrough(User $u, ?Collection $rows = null): Carbon
    {
        $group = $this->groupFor($u);
        $last = $rows
            ? $rows->whereIn('status', ['submitted', 'approved'])->map(fn ($r) => $r->date_to)->max()
            : DtrSubmission::where('user_id', $u->id)->whereIn('status', ['submitted', 'approved'])->max('date_to');

        return $last
            ? Carbon::parse($last)->startOfDay()
            : $this->baseline($u, $group);
    }

    /** @return array{from:Carbon,to:?Carbon,group:string}|null */
    public function nextPeriod(User $u, ?Collection $rows = null): ?array
    {
        $group = $this->groupFor($u);
        if (! $group) {
            return null;
        }
        // A period HR returned must be redone before anything later, even though later periods are already covered.
        $returned = $rows
            ? $rows->where('status', 'returned')->sortBy('date_from')->first()
            : DtrSubmission::where('user_id', $u->id)->where('status', 'returned')->orderBy('date_from')->first();
        if ($returned) {
            return ['from' => $returned->date_from->copy()->startOfDay(), 'to' => $returned->date_to->copy()->startOfDay(), 'group' => $group];
        }

        $from = $this->coveredThrough($u, $rows)->addDay();

        return [
            'from'  => $from,
            'to'    => $group === 'plantilla' ? $from->copy()->endOfMonth()->startOfDay() : null,
            'group' => $group,
        ];
    }

    /** End of the period the due/lock dates count from (non-plantilla: the expected cycle after the last covered day). */
    public function referenceEnd(User $u, ?Collection $rows = null): Carbon
    {
        $p = $this->nextPeriod($u, $rows);

        return $p['to'] ?? $p['from']->copy()->addDays($this->settings($p['group'])->expected_cycle_days - 1);
    }

    public function dueDate(User $u, ?Collection $rows = null): Carbon
    {
        $group = $this->groupFor($u);

        return $this->referenceEnd($u, $rows)->addDays($this->settings($group)->due_days_after_period_end);
    }

    public function lockDate(User $u, ?Collection $rows = null): Carbon
    {
        $group = $this->groupFor($u);

        return $this->addWorkingDays($this->referenceEnd($u, $rows), $this->settings($group)->auto_lock_working_days, $u->emp_category);
    }

    /** Skips Saturdays, Sundays and whole-day holidays that apply to the category. */
    public function addWorkingDays(Carbon $from, int $n, ?string $empCategory = null): Carbon
    {
        $holidays = ($this->holidayCache ?? Holiday::where('is_active', true)->get())
            ->filter(fn (Holiday $h) => $h->excusesWork() && ! $h->isPartial() && $h->appliesToEmployee($empCategory));

        $d = $from->copy();
        while ($n > 0) {
            $d->addDay();
            if ($d->isWeekend() || $holidays->contains(fn (Holiday $h) => $h->appliesOn($d))) {
                continue;
            }
            $n--;
        }

        return $d;
    }

    /** @throws ValidationException */
    public function validateRange(User $u, string $from, string $to, ?Carbon $today = null): void
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $period = $this->nextPeriod($u);
        if (! $period) {
            $this->fail('date_from', 'Your employment category does not submit a DTR period.');
        }
        $f = Carbon::parse($from)->startOfDay();
        $t = Carbon::parse($to)->startOfDay();

        if (! $f->isSameDay($period['from'])) {
            $this->fail('date_from', 'Your next period starts on ' . $period['from']->format('F j, Y') . '.');
        }
        if ($period['group'] === 'plantilla' && ! $t->isSameDay($period['to'])) {
            $this->fail('date_to', 'Plantilla DTR is submitted for the whole month, ending ' . $period['to']->format('F j, Y') . '.');
        }
        if ($t->lt($f)) {
            $this->fail('date_to', 'The end date cannot be before the start date.');
        }
        if ($period['group'] === 'plantilla' && $t->gte($today)) {
            $this->fail('date_to', 'You can submit after the month ends.');
        }
        if ($t->gt($today)) {
            $this->fail('date_to', 'You can only submit a period that has already ended.');
        }
        if ($f->diffInDays($t) + 1 > self::MAX_RANGE_DAYS) {
            $this->fail('date_to', 'A period cannot be longer than ' . self::MAX_RANGE_DAYS . ' days.');
        }
    }

    /**
     * Employee submits a period. Plantilla always submits the next calendar month; non-plantilla pass their declared range.
     * Stamps the per-record penned_submitted_* columns (payroll-locked and advance rows excluded) so the existing
     * review/Hazard logic keeps working.
     *
     * @throws ValidationException
     */
    public function submit(User $u, ?string $from, ?string $to, ?Carbon $now = null): DtrSubmission
    {
        $now = ($now ?? now())->copy();
        $period = $this->nextPeriod($u);
        if (! $period) {
            $this->fail('date_from', 'Your employment category does not submit a DTR period.');
        }
        if ($period['group'] === 'plantilla') {
            $from = $period['from']->toDateString();
            $to = $period['to']->toDateString();
        } elseif (! $from || ! $to) {
            $this->fail('date_from', 'Enter the start and end dates of your cut-off period.');
        }
        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();

        $this->validateRange($u, $from, $to, $now);

        $locked = DtrSubmission::where('user_id', $u->id)->whereNotNull('locked_at')
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)->exists();
        if ($locked) {
            $this->fail('date_from', 'This period is locked. Ask HR to unlock it.');
        }

        $due = $this->dueDate($u);
        $late = $now->copy()->startOfDay()->gt($due) ? (int) $due->diffInDays($now->copy()->startOfDay()) : 0;

        return DB::transaction(function () use ($u, $period, $from, $to, $late, $now) {
            $sub = DtrSubmission::where('user_id', $u->id)->whereDate('date_from', $from)
                ->whereIn('status', ['open', 'returned'])->first()
                ?? new DtrSubmission(['user_id' => $u->id, 'date_from' => $from]);

            $sub->fill([
                'group' => $period['group'], 'date_to' => $to, 'status' => 'submitted', 'submitted_at' => $now,
                'reviewed_at' => null, 'reviewed_by' => null, 'late_days' => $late, 'totals' => $this->totals($u->id, $from, $to),
            ])->save();

            DtrRecord::where('user_id', $u->id)->whereBetween('work_date', [$from, $to])
                ->where('is_locked', false)->where('is_advance', false)->whereNull('penned_submitted_at')
                ->update(['penned_submitted_at' => $now, 'penned_submitted_by' => $u->id]);

            return $sub;
        });
    }

    /** True when the employee may no longer edit penned entries for this work date (locked, submitted or approved). */
    public function isPennedLocked(int $userId, string $workDate): bool
    {
        return DtrSubmission::where('user_id', $userId)
            ->where('date_from', '<=', $workDate)->where('date_to', '>=', $workDate)
            ->where(fn ($q) => $q->whereNotNull('locked_at')->orWhereIn('status', ['submitted', 'approved']))
            ->exists();
    }

    /** @return array{present:int,absent:int,on_leave:int,late_minutes:float,undertime_minutes:float,hours:float} */
    private function totals(int $userId, string $from, string $to): array
    {
        $r = DtrRecord::where('user_id', $userId)->whereBetween('work_date', [$from, $to])->get();

        return [
            'present'           => $r->where('attendance_status', 'present')->count(),
            'absent'            => $r->where('attendance_status', 'absent')->count(),
            'on_leave'          => $r->where('attendance_status', 'on_leave')->count(),
            'late_minutes'      => round((float) $r->sum('late_minutes'), 2),
            'undertime_minutes' => round((float) $r->sum('undertime_minutes'), 2),
            'hours'             => round((float) $r->sum('hours_worked'), 2),
        ];
    }

    // ── HR actions ────────────────────────────────────────────────────────────

    public function approve(DtrSubmission $s, User $by): void
    {
        if ($s->status !== 'submitted') {
            $this->fail('status', 'Only a submitted period can be approved.');
        }

        DB::transaction(function () use ($s, $by) {
            $s->update(['status' => 'approved', 'reviewed_at' => now(), 'reviewed_by' => $by->id]);

            DtrRecord::where('user_id', $s->user_id)->whereBetween('work_date', [$s->date_from->toDateString(), $s->date_to->toDateString()])
                ->whereNotNull('penned_submitted_at')->whereNull('penned_reviewed_at')
                ->update(['penned_reviewed_at' => now(), 'penned_reviewed_by' => $by->id]);
        });
    }

    /** Locks one employee's period, creating an `open` placeholder when nothing was submitted yet. */
    public function lock(User $employee, string $from, string $to, ?User $by, ?string $reason = null, string $source = 'manual'): DtrSubmission
    {
        $group = $this->groupFor($employee) ?? $this->fail('user_id', 'This employee does not submit a DTR period.');

        $sub = DtrSubmission::where('user_id', $employee->id)->whereDate('date_from', $from)->whereDate('date_to', $to)->first()
            ?? DtrSubmission::where('user_id', $employee->id)->whereDate('date_from', $from)->whereIn('status', ['open', 'returned'])->first();
        if (! $sub) {
            $sub = new DtrSubmission(['user_id' => $employee->id, 'date_from' => $from, 'date_to' => $to, 'group' => $group]);
        }
        $sub->fill([
            'locked_at' => now(), 'locked_by' => $source === 'manual' ? $by?->id : null, 'lock_source' => $source,
            'lock_reason' => $reason, 'unlocked_at' => null, 'unlocked_by' => null, 'unlock_reason' => null,
        ])->save();

        return $sub;
    }

    /** Unlocks a period. A submitted/approved one goes back to the employee (`returned`) with its stamps cleared. */
    public function unlock(DtrSubmission $s, User $by, string $reason): void
    {
        if (mb_strlen(trim($reason)) < 5) {
            $this->fail('reason', 'Give a reason for unlocking (at least 5 characters).');
        }

        DB::transaction(function () use ($s, $by, $reason) {
            $returning = in_array($s->status, ['submitted', 'approved'], true);

            $s->update([
                'locked_at' => null, 'locked_by' => null, 'lock_source' => null, 'lock_reason' => null,
                'unlocked_at' => now(), 'unlocked_by' => $by->id, 'unlock_reason' => trim($reason),
                'status' => $returning ? 'returned' : $s->status,
                'reviewed_at' => $returning ? null : $s->reviewed_at, 'reviewed_by' => $returning ? null : $s->reviewed_by,
            ]);

            if ($returning) {
                $this->clearStamps($s);
            }
        });

        $label = $s->date_from->format('M j') . ' – ' . $s->date_to->format('M j, Y');
        $returned = in_array($s->fresh()->status, ['returned'], true);
        NotificationService::notifyUser(
            $s->user, 'DTR Submission', $label, $returned ? 'DTR returned for correction' : 'DTR period unlocked',
            route('hr.my-dtr.index'), trim($reason),
        );
    }

    /** @return int number of employees affected (or that would be, on a dry run) */
    public function bulkLock(string $group, string $from, string $to, User $by, bool $dryRun = false): int
    {
        $n = 0;
        foreach ($this->groupEmployees($group) as $u) {
            $blocked = DtrSubmission::where('user_id', $u->id)->where('date_from', '<=', $to)->where('date_to', '>=', $from)
                ->where(fn ($q) => $q->whereIn('status', ['submitted', 'approved'])->orWhereNotNull('locked_at'))->exists();
            if ($blocked) {
                continue;
            }
            $n++;
            if (! $dryRun) {
                $this->lock($u, $from, $to, $by);
            }
        }

        return $n;
    }

    /** @return int number of periods affected (or that would be, on a dry run) */
    public function bulkUnlock(string $group, string $from, string $to, User $by, ?string $reason, bool $dryRun = false): int
    {
        $rows = DtrSubmission::where('group', $group)->whereNotNull('locked_at')
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)->get();

        if (! $dryRun) {
            $rows->each(fn (DtrSubmission $s) => $this->unlock($s, $by, (string) $reason));
        }

        return $rows->count();
    }

    /** HR corrects a declared range. Re-stamps the penned records when the period was already submitted. */
    public function adjustRange(DtrSubmission $s, string $from, string $to, User $by): void
    {
        if ($s->status === 'approved') {
            $this->fail('status', 'An approved period cannot be adjusted. Unlock it first.');
        }
        $f = Carbon::parse($from)->startOfDay();
        $t = Carbon::parse($to)->startOfDay();
        if ($t->lt($f) || $f->diffInDays($t) + 1 > self::MAX_RANGE_DAYS) {
            $this->fail('date_to', 'The range must be at most ' . self::MAX_RANGE_DAYS . ' days and end after it starts.');
        }
        $overlap = DtrSubmission::where('user_id', $s->user_id)->where('id', '<>', $s->id)
            ->whereIn('status', ['submitted', 'approved'])
            ->where('date_from', '<=', $t->toDateString())->where('date_to', '>=', $f->toDateString())->exists();
        if ($overlap) {
            $this->fail('date_from', 'That range overlaps another submitted period.');
        }

        DB::transaction(function () use ($s, $f, $t) {
            $submitted = $s->status === 'submitted';
            if ($submitted) {
                $this->clearStamps($s);
            }
            $s->update(['date_from' => $f->toDateString(), 'date_to' => $t->toDateString()]);
            if ($submitted) {
                DtrRecord::where('user_id', $s->user_id)->whereBetween('work_date', [$f->toDateString(), $t->toDateString()])
                    ->where('is_locked', false)->where('is_advance', false)->whereNull('penned_submitted_at')
                    ->update(['penned_submitted_at' => $s->submitted_at, 'penned_submitted_by' => $s->user_id]);
            }
        });
    }

    /** Clears submit/review stamps on a period's records; payroll-locked records are never touched. */
    private function clearStamps(DtrSubmission $s): void
    {
        DtrRecord::where('user_id', $s->user_id)->whereBetween('work_date', [$s->date_from->toDateString(), $s->date_to->toDateString()])
            ->where('is_locked', false)
            ->update([
                'penned_submitted_at' => null, 'penned_submitted_by' => null,
                'penned_reviewed_at' => null, 'penned_reviewed_by' => null,
            ]);
    }

    /** @return \Illuminate\Support\Collection<int, User> active employees of a group */
    public function groupEmployees(string $group)
    {
        $cats = $group === 'plantilla' ? self::PLANTILLA : self::NON_PLANTILLA;

        return User::employees()->where('status', 'active')->whereIn('emp_category', $cats)->get();
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
