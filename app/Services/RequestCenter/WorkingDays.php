<?php

namespace App\Services\RequestCenter;

use App\Models\HR\Holiday;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/** ARTA working days: Monday to Friday, less whole-day regular and special non-working holidays. */
class WorkingDays
{
    public function add(CarbonInterface $from, int $days): Carbon
    {
        $date = Carbon::instance($from)->startOfDay();
        while ($days > 0) {
            $date->addDay();
            if ($this->isWorking($date)) {
                $days--;
            }
        }

        return $date;
    }

    /** Working days after $from, up to and including $to. */
    public function between(CarbonInterface $from, CarbonInterface $to): int
    {
        $date = Carbon::instance($from)->startOfDay();
        $end = Carbon::instance($to)->startOfDay();
        $count = 0;
        while ($date->lt($end)) {
            $date->addDay();
            $count += $this->isWorking($date) ? 1 : 0;
        }

        return $count;
    }

    private function isWorking(Carbon $date): bool
    {
        return ! $date->isWeekend() && ! Holiday::isNonWorking($date->toDateString());
    }
}
