<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Http\Requests\HR\HolidayRequest;
use App\Jobs\HR\RegenerateDtrForHoliday;
use App\Models\HR\Holiday;
use Carbon\Carbon;
use Inertia\Inertia;

class HolidayController extends Controller
{
    public function index()
    {
        $this->authorize('hr.dtr.manage');

        return Inertia::render('HR/Holidays/Index', [
            'holidays' => Holiday::orderBy('holiday_date')->get(),
        ]);
    }

    public function store(HolidayRequest $request)
    {
        $holiday = Holiday::create($request->holidayData());

        $this->refreshDtr($holiday->name, $this->affectedDates($holiday));

        return back()->with('success', 'Holiday added.');
    }

    public function update(HolidayRequest $request, Holiday $holiday)
    {
        // The old and the new date/coverage can both have stale DTR rows.
        $dates = $this->affectedDates($holiday);

        $holiday->update($request->holidayData());

        $this->refreshDtr($holiday->name, array_merge($dates, $this->affectedDates($holiday)));

        return back()->with('success', 'Holiday updated.');
    }

    public function destroy(Holiday $holiday)
    {
        $this->authorize('hr.dtr.manage');

        $dates = $this->affectedDates($holiday);
        $name  = $holiday->name;

        $holiday->delete();

        $this->refreshDtr($name, $dates);

        return back()->with('success', 'Holiday removed.');
    }

    /** Every past date this holiday lands on (its own date plus yearly repeats). */
    private function affectedDates(Holiday $holiday): array
    {
        $date  = Carbon::parse($holiday->holiday_date);
        $dates = [$date->toDateString()];

        if ($holiday->is_recurring) {
            for ($y = $date->year + 1; $y <= now()->year; $y++) {
                if (checkdate($date->month, $date->day, $y)) {
                    $dates[] = Carbon::create($y, $date->month, $date->day)->toDateString();
                }
            }
        }

        return $dates;
    }

    /** Queue a regeneration of the DTR rows that already exist on the affected (non-future) dates. */
    private function refreshDtr(string $name, array $dates): void
    {
        $dates = array_values(array_unique(array_filter($dates, fn ($d) => $d <= now()->toDateString())));

        if ($dates !== []) {
            RegenerateDtrForHoliday::dispatch($dates, $name, auth()->id());
        }
    }
}
