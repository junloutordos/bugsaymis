<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Services\Rewards\PraiseScoringService;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseEvaluationController extends Controller
{
    public function __construct(
        private PraiseWorkflowService $workflow,
        private PraiseScoringService $scoring,
    ) {
    }

    public function panel(Request $request)
    {
        $this->authorize('rewards.evaluate');

        $nominations = PraiseNomination::with(['awardType.criteria', 'nominee'])
            ->whereIn('status', [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION])
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($n) use ($request) {
                $myScores = $n->criterionScores()->where('rater_id', $request->user()->id)->get()->keyBy('criterion_id');
                $n->my_scores = $myScores;
                $n->criterion_averages = $this->scoring->criterionAverages($n);
                $n->raters_complete = $this->scoring->distinctRatersWhoScoredAllCriteria($n);
                $n->composition_progress = $n->awardType->hasRaterComposition()
                    ? $this->scoring->ratersMeetingComposition($n)['progress']
                    : null;

                return $n;
            });

        return Inertia::render('Rewards/Evaluations/Panel', ['nominations' => $nominations]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.evaluate');

        $data = $request->validate([
            'criterion_scores' => 'required|array|min:1',
            'criterion_scores.*.criterion_id' => 'required|exists:praise_award_criteria,id',
            'criterion_scores.*.score' => 'required|numeric|min:0|max:100',
            'criterion_scores.*.remarks' => 'nullable|string',
        ]);

        $this->workflow->recordEvaluation($praiseNomination, $data['criterion_scores'], $request->user());

        return back()->with('success', 'Evaluation submitted.');
    }
}
