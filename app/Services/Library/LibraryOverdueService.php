<?php

namespace App\Services\Library;

use App\Models\HR\Holiday;
use App\Models\SchoolCalendarEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Overdue = school days after the due date up to the return date (or today when
 * still out). Weekends, holidays and campus-wide class suspensions don't count.
 */
class LibraryOverdueService
{
    /** @var array<string, true> Y-m-d => closed, for the loaded window */
    private array $closed = [];

    private array $recurring = [];

    /**
     * Sets `overdue_days` (int, 0 when on time) on every borrowing in the collection.
     */
    public function annotate(Collection $borrowings): void
    {
        $today = CarbonImmutable::today('Asia/Manila');
        $min = null;
        foreach ($borrowings as $b) {
            $due = CarbonImmutable::parse($b->due_date);
            $min = $min === null || $due->lt($min) ? $due : $min;
        }
        if ($min === null) {
            return;
        }
        $this->load($min, $today);

        foreach ($borrowings as $b) {
            $end = $b->return_date ? CarbonImmutable::parse($b->return_date) : $today;
            $b->overdue_days = $this->schoolDaysBetween(CarbonImmutable::parse($b->due_date), $end);
        }
    }

    public function schoolDaysBetween(CarbonImmutable $due, CarbonImmutable $end): int
    {
        $count = 0;
        for ($d = $due->addDay(); $d->lte($end); $d = $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            if (isset($this->closed[$d->toDateString()]) || isset($this->recurring[$d->format('m-d')])) {
                continue;
            }
            $count++;
        }

        return $count;
    }

    private function load(CarbonImmutable $from, CarbonImmutable $to): void
    {
        $this->closed = SchoolCalendarEvent::whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereNull('start_time')
            ->whereNull('grade_level')
            ->pluck('date')
            ->mapWithKeys(fn ($d) => [CarbonImmutable::parse($d)->toDateString() => true])
            ->all();

        // Whole-day closures for everyone only: a half-day / time-range holiday leaves the
        // library open, and so does a suspension that targets one employee category.
        $holidays = Holiday::where('is_active', true)
            ->where('coverage', Holiday::COVERAGE_FULL)
            ->where('applies_to', Holiday::AUDIENCE_ALL)
            ->whereIn('type', ['regular', 'special_non_working'])
            ->get(['holiday_date', 'is_recurring']);

        $this->recurring = [];
        foreach ($holidays as $h) {
            $date = CarbonImmutable::parse($h->holiday_date);
            if ($h->is_recurring) {
                $this->recurring[$date->format('m-d')] = true;
            } elseif ($date->between($from, $to)) {
                $this->closed[$date->toDateString()] = true;
            }
        }
    }
}
