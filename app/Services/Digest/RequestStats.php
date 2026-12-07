<?php

namespace App\Services\Digest;

use App\Services\ExecutiveDashboardService;
use Illuminate\Support\Facades\DB;

/** Counts of requests filed in a period against the equal-length period before it (quarterly/annual roll-ups). */
class RequestStats
{
    /**
     * @param  int|null  $userId  null = whole campus
     * @return array{filed:int, previous:int}
     */
    public function filed(DigestPeriod $period, ?int $userId = null): array
    {
        $days = $period->start->diffInDays($period->end) + 1;
        $prevStart = $period->start->subDays($days);
        $prevEnd = $period->start->subDay();

        return [
            'filed' => $this->count($period->start->toDateString(), $period->end->toDateString(), $userId),
            'previous' => $this->count($prevStart->toDateString(), $prevEnd->toDateString(), $userId),
        ];
    }

    private function count(string $from, string $to, ?int $userId): int
    {
        $total = 0;
        foreach (ExecutiveDashboardService::REQUEST_MODULES as $cfg) {
            $total += DB::table($cfg['table'])
                ->when($userId, fn ($q) => $q->where($cfg['user'], $userId))
                ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
                ->count();
        }

        return $total;
    }
}
