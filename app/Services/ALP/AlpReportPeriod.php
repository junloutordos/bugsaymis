<?php

namespace App\Services\ALP;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\SchoolYear;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The periods an ALP report can cover (SWR-2026-0069) and their dates. Quarter dates come from the school year's
 * Quarter Calendar; months are offered for the attendance reports only (SWR-2026-0066).
 */
class AlpReportPeriod
{
    private const QUARTERS = ['1st Quarter' => [1], '2nd Quarter' => [2], '3rd Quarter' => [3], '4th Quarter' => [4], '1st Semester' => [1, 2], '2nd Semester' => [3, 4]];

    public const YEAR_END = 'Year-end';

    public const MONTHLY_TYPES = ['attendance_summary', 'attendance_infractions'];

    /** @return string[] */
    public function options(SchoolYear $sy, string $reportType): array
    {
        $options = [...array_keys(self::QUARTERS), self::YEAR_END];

        if (in_array($reportType, self::MONTHLY_TYPES, true) && $sy->start_date && $sy->end_date) {
            $end = Carbon::parse($sy->end_date)->startOfMonth();
            for ($month = Carbon::parse($sy->start_date)->startOfMonth(); $month->lte($end); $month->addMonth()) {
                $options[] = $month->format('F Y');
            }
        }

        return $options;
    }

    /**
     * [from, to] as Y-m-d; a null side is unbounded. Year-end is the whole cycle.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function range(SchoolYear $sy, string $reportType, string $period): array
    {
        if (! in_array($period, $this->options($sy, $reportType), true)) {
            throw ValidationException::withMessages(['period' => 'Choose a period from the list.']);
        }
        if ($period === self::YEAR_END) {
            return [null, null];
        }
        if (! isset(self::QUARTERS[$period])) {
            $month = Carbon::createFromFormat('!F Y', $period);

            return [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
        }

        $quarters = SchoolYearQuarter::where('school_year_id', $sy->id)->get()->keyBy('quarter');
        $numbers = self::QUARTERS[$period];
        $first = $quarters->get($numbers[0]);
        $last = collect($numbers)->reverse()->map(fn ($n) => $quarters->get($n))->filter()->first();
        if (! $first) {
            throw ValidationException::withMessages(['period' => "The dates of the {$period} are not set yet. Ask for them to be entered in the Quarter Calendar."]);
        }

        $previousEnd = $quarters->get($numbers[0] - 1)?->end_date;
        $from = $first->start_date ?? $previousEnd?->copy()->addDay();
        $next = $quarters->get($last->quarter + 1)?->start_date;
        $to = $last->end_date ?? $next?->copy()->subDay();

        return [$from?->toDateString(), $to?->toDateString()];
    }
}
