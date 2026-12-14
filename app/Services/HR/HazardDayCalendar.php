<?php

namespace App\Services\HR;

use App\Models\HR\EmployeeSchedule;
use App\Models\HR\LeaveApplication;
use App\Models\HR\StudyLeavePeriod;
use App\Models\TravelRequest;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What is already known about a date that has no usable DTR record: is it a working day for
 * this employee, and is an absence from campus already approved. Loaded once per report.
 */
class HazardDayCalendar
{
    /** Travel requests that the Campus Director has approved, whatever processing followed. */
    private const APPROVED_TRAVEL = [
        'ocd_approved', 'transport_arranged', 'cash_advance_processing', 'dv_created', 'released', 'completed', 'liquidated',
    ];

    private Collection $schedules;
    private Collection $leaves;
    private Collection $studyLeaves;
    private Collection $travels;

    /** @var array<string, Collection> holidays per emp_category, keyed Y-m-d */
    private array $holidays = [];

    public function load(Collection $users, string $from, string $to): self
    {
        $ids = $users->pluck('id');

        $this->schedules = EmployeeSchedule::whereIn('user_id', $ids)->orderByDesc('effective_date')->get()->groupBy('user_id');

        $this->leaves = LeaveApplication::with('leaveType')->whereIn('user_id', $ids)->where('status', 'approved')
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)->get()->groupBy('user_id');

        $this->studyLeaves = StudyLeavePeriod::whereIn('user_id', $ids)->where('type', StudyLeavePeriod::TYPE_FULL)
            ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)->get()->groupBy('user_id');

        $this->travels = TravelRequest::whereIn('traveler_id', $ids)->whereIn('status', self::APPROVED_TRAVEL)
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get()->groupBy('traveler_id');

        $this->holidays = [];
        $calendar = new HolidayCalendar();
        foreach ($users->pluck('emp_category')->unique() as $category) {
            $this->holidays[(string) $category] = $calendar->forRange($from, $to, $category);
        }

        return $this;
    }

    /** A day the employee is expected to report: not a whole-day holiday and in their official work week. */
    public function isWorkingDay(User $user, string $date): bool
    {
        $holiday = $this->holidays[(string) $user->emp_category]?->get($date);
        if ($holiday?->excusesWork() && ! $holiday->isPartial()) {
            return false;
        }

        $schedules = $this->schedules->get($user->id, collect());
        // Same pick as DTR generation: the approved schedule in force, else the default one.
        $schedule = $schedules->first(fn (EmployeeSchedule $s) => $s->status === 'approved'
                && $s->effective_date && $s->effective_date->toDateString() <= $date
                && (! $s->end_date || $s->end_date->toDateString() >= $date))
            ?? $schedules->firstWhere('is_default', true);

        return $schedule ? $schedule->isWorkDay($date) : ! \Carbon\Carbon::parse($date)->isWeekend();
    }

    /** @return array{kind: string, label: string}|null an approved reason to be away on that date */
    public function absence(User $user, string $date): ?array
    {
        $leave = $this->leaves->get($user->id, collect())->first(fn (LeaveApplication $l) => $l->coversDate($date));
        if ($leave) {
            return ['kind' => 'leave', 'label' => $leave->leaveType->name ?? 'Leave'];
        }

        if ($this->studyLeaves->get($user->id, collect())->contains(fn (StudyLeavePeriod $p) => $p->covers($date))) {
            return ['kind' => 'leave', 'label' => 'Study Leave'];
        }

        $travels = $this->travels->get($user->id, collect())->contains(
            fn (TravelRequest $t) => $t->start_date->toDateString() <= $date && $t->end_date->toDateString() >= $date
        );

        return $travels ? ['kind' => 'travel', 'label' => 'Official Travel'] : null;
    }
}
