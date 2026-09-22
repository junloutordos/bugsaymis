<?php

namespace App\Services\Rewards;

use App\Models\EmployeeIPCR;
use App\Models\PraiseAwardType;
use App\Models\User;
use Carbon\Carbon;

class PraiseQualificationService
{
    private const PASSING_ADJECTIVALS = ['Very Satisfactory', 'Outstanding'];

    public function evaluate(User $nominee, PraiseAwardType $awardType): array
    {
        $yearsEmployed = $this->yearsEmployed($nominee);
        $vsRatings = $this->recentAdjectivalRatings($nominee, $awardType->min_vs_rating_periods ?? 0);

        return [
            'years_employed' => $yearsEmployed,
            'years_employed_ok' => $awardType->min_years_employed === null
                || $yearsEmployed >= $awardType->min_years_employed,
            'vs_ratings' => $vsRatings,
            'vs_rating_ok' => $awardType->min_vs_rating_periods === null
                || (count($vsRatings) >= $awardType->min_vs_rating_periods
                    && collect($vsRatings)->every(fn ($r) => in_array($r, self::PASSING_ADJECTIVALS, true))),
        ];
    }

    private function yearsEmployed(User $nominee): int
    {
        $earliest = $nominee->serviceRecordEntries()
            ->where('credited_as_government_service', true)
            ->orderBy('service_from')
            ->value('service_from');

        if (! $earliest) {
            return 0;
        }

        return Carbon::parse($earliest)->diffInYears(now());
    }

    private function recentAdjectivalRatings(User $nominee, int $periods): array
    {
        if ($periods <= 0) {
            return [];
        }

        return EmployeeIPCR::where('employee_ipcrs.user_id', $nominee->id)
            ->where('employee_ipcrs.status', EmployeeIPCR::STATUS_DIRECTOR_SIGNED)
            ->whereNotNull('employee_ipcrs.final_adjectival_rating')
            ->join('ipcr_rating_periods', 'employee_ipcrs.rating_period_id', '=', 'ipcr_rating_periods.id')
            ->orderByDesc('ipcr_rating_periods.year')
            ->orderByDesc('ipcr_rating_periods.semester')
            ->limit($periods)
            ->pluck('employee_ipcrs.final_adjectival_rating')
            ->toArray();
    }
}
