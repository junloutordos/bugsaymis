<?php

namespace App\Services\Rewards;

use App\Models\PraiseAppeal;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\Reward;
use Illuminate\Support\Facades\DB;

class PraiseAnnualReportService
{
    public function compile(int $year): array
    {
        $nominations = PraiseNomination::whereYear('created_at', $year)->get();

        $summary = [
            'total_nominations' => $nominations->count(),
            'total_awarded' => $nominations->where('status', PraiseNomination::STATUS_AWARDED)->count(),
        ];

        $byType = PraiseNomination::whereYear('created_at', $year)
            ->where('status', PraiseNomination::STATUS_AWARDED)
            ->select('award_type_id', DB::raw('count(*) as total'))
            ->with('awardType:id,name')
            ->groupBy('award_type_id')
            ->get();

        $nominationIds = $nominations->pluck('id');
        $forwards = PraiseSystemForward::whereIn('nomination_id', $nominationIds)->get();
        $systemForwards = [
            'total' => $forwards->count(),
            'by_status' => [
                'submitted' => $forwards->where('status', 'submitted')->count(),
                'approved' => $forwards->where('status', 'approved')->count(),
                'rejected' => $forwards->where('status', 'rejected')->count(),
                'deferred' => $forwards->where('status', 'deferred')->count(),
            ],
        ];

        $appeals = PraiseAppeal::whereIn('nomination_id', $nominationIds)->get();
        $appealsSummary = [
            'total' => $appeals->count(),
            'by_status' => [
                'pending' => $appeals->where('status', 'pending')->count(),
                'denied' => $appeals->where('status', 'denied')->count(),
                'granted' => $appeals->where('status', 'granted')->count(),
            ],
        ];

        $incentives = Reward::whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))
            ->select(DB::raw('count(*) as count'), DB::raw('sum(incentive_value) as total_value'))
            ->first();

        return [
            'year' => $year,
            'summary' => $summary,
            'by_type' => $byType,
            'system_forwards' => $systemForwards,
            'appeals' => $appealsSummary,
            'incentives' => [
                'count' => (int) ($incentives->count ?? 0),
                'total_value' => (float) ($incentives->total_value ?? 0),
            ],
        ];
    }
}
