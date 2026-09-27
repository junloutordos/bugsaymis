<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Reward;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class RecognitionReportController extends Controller
{
    public function dashboard()
    {
        $this->authorize('rewards.view');

        $stats = [
            'total_nominations' => PraiseNomination::count(),
            'submitted' => PraiseNomination::where('status', PraiseNomination::STATUS_SUBMITTED)->count(),
            'under_evaluation' => PraiseNomination::whereIn('status', [
                PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION,
            ])->count(),
            'evaluated' => PraiseNomination::where('status', PraiseNomination::STATUS_EVALUATED)->count(),
            'approved' => PraiseNomination::where('status', PraiseNomination::STATUS_APPROVED)->count(),
            'rejected' => PraiseNomination::whereIn('status', [
                PraiseNomination::STATUS_SCREENED_FAIL, PraiseNomination::STATUS_REJECTED,
            ])->count(),
            'awarded' => PraiseNomination::where('status', PraiseNomination::STATUS_AWARDED)->count(),
        ];

        $byType = PraiseNomination::select('award_type_id', DB::raw('count(*) as total'))
            ->with('awardType:id,name')
            ->groupBy('award_type_id')
            ->get();

        $recentAwards = Reward::with(['nomination.nominee', 'nomination.awardType'])
            ->orderByDesc('award_date')
            ->limit(10)
            ->get();

        return Inertia::render('Rewards/Dashboard', compact('stats', 'byType', 'recentAwards'));
    }

    public function report(Request $request)
    {
        $this->authorize('rewards.view');

        $year = $request->get('year', now()->year);
        $typeId = $request->get('award_type_id');

        $query = PraiseNomination::with(['awardType', 'nominee', 'reward'])->whereYear('created_at', $year);
        if ($typeId) {
            $query->where('award_type_id', $typeId);
        }
        $nominations = $query->orderByDesc('created_at')->get();

        $awardsByIncentive = Reward::select('incentive_type', DB::raw('count(*) as count'), DB::raw('sum(incentive_value) as total_value'))
            ->whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))
            ->groupBy('incentive_type')
            ->get();

        return Inertia::render('Rewards/Reports/Index', [
            'nominations' => $nominations,
            'awardsByIncentive' => $awardsByIncentive,
            'awardTypes' => PraiseAwardType::orderBy('name')->get(['id', 'name']),
            'filters' => compact('year', 'typeId'),
        ]);
    }

    public function annual(Request $request, \App\Services\Rewards\PraiseAnnualReportPdfService $pdf)
    {
        $this->authorize('rewards.view');

        $year = (int) $request->get('year', now()->year);
        $path = $pdf->generate($year);

        return redirect(\Illuminate\Support\Facades\Storage::disk('s3')->temporaryUrl($path, now()->addMinutes(5)));
    }
}
