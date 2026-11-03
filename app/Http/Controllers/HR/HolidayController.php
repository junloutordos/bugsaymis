<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Http\Requests\HR\HolidayRequest;
use App\Jobs\HR\RegenerateDtrForHoliday;
use App\Models\HR\Holiday;
use App\Services\HR\WorkSuspensionCalendarSync;
use Carbon\Carbon;
use Inertia\Inertia;

class HolidayController extends Controller
{
    public function index()
    {
        $this->authorize('hr.dtr.manage');

        return Inertia::render('HR/Holidays/Index', [
            'holidays'  => Holiday::orderBy('holiday_date')->get(),
            'audiences' => collect(Holiday::AUDIENCES)->map(fn ($a) => [
                'value' => $a,
                'label' => $a === Holiday::AUDIENCE_ALL ? 'All employees' : $a,
                // Recorded in the Academic Calendar as a class suspension (see WorkSuspensionCalendarSync).
                'suspends_classes' => in_array($a, Holiday::CLASS_SUSPENDING_AUDIENCES, true),
            ])->values(),
        ]);
    }

    public function store(HolidayRequest $request, WorkSuspensionCalendarSync $calendar)
    {
        $holiday = Holiday::create($request->holidayData());

        $calendar->sync($holiday, auth()->id());
        $this->refreshDtr($holiday->name, $this->affectedDates($holiday), [$holiday->applies_to]);

        return back()->with('success', 'Holiday added.');
    }

    public function update(HolidayRequest $request, Holiday $holiday, WorkSuspensionCalendarSync $calendar)
    {
        // The old and the new date/coverage/audience can all have stale DTR rows.
        $dates     = $this->affectedDates($holiday);
        $audiences = [$holiday->applies_to];

        $holiday->update($request->holidayData());

        $calendar->sync($holiday, auth()->id());
        $this->refreshDtr(
            $holiday->name,
            array_merge($dates, $this->affectedDates($holiday)),
            array_merge($audiences, [$holiday->applies_to])
        );

        return back()->with('success', 'Holiday updated.');
    }

    public function destroy(Holiday $holiday)
    {
        $this->authorize('hr.dtr.manage');

        $dates     = $this->affectedDates($holiday);
        $audiences = [$holiday->applies_to];
        $name      = $holiday->name;

        // Its Academic Calendar entry (holiday_id) goes with it through the foreign key.
        $holiday->delete();

        $this->refreshDtr($name, $dates, $audiences);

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
    private function refreshDtr(string $name, array $dates, array $audiences): void
    {
        $dates = array_values(array_unique(array_filter($dates, fn ($d) => $d <= now()->toDateString())));

        if ($dates !== []) {
            RegenerateDtrForHoliday::dispatch($dates, $name, auth()->id(), array_values(array_unique($audiences)));
        }
    }
}
