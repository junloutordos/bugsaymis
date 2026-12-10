<?php

namespace App\Services\HR;

use App\Models\HR\LeaveType;
use Carbon\Carbon;

/** The one place that turns a list of leave dates into days applied. */
class LeaveDayCounter
{
    /** Calendar days for types that count weekends and holidays (Maternity, Paternity); Monday to Friday otherwise. */
    public function count(array $dates, ?LeaveType $type = null): float
    {
        $dates = array_values(array_unique(array_map(fn ($d) => Carbon::parse($d)->toDateString(), $dates)));

        if ($type?->counts_calendar_days) {
            return (float) count($dates);
        }

        return (float) collect($dates)->reject(fn ($d) => Carbon::parse($d)->isWeekend())->count();
    }
}
