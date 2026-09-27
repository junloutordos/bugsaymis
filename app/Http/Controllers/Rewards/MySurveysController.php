<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class MySurveysController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index(Request $request)
    {
        $surveys = PraiseSurveyRoster::where('respondent_type', 'user')
            ->where('user_id', $request->user()->id)
            ->with('criterion.awardType')
            ->get()
            ->reject(fn ($roster) => $roster->hasResponded())
            ->values();

        return Inertia::render('Rewards/MySurveys/Index', ['surveys' => $surveys]);
    }

    private function findOwnPendingRoster(Request $request, int $rosterId): PraiseSurveyRoster
    {
        $roster = PraiseSurveyRoster::where('id', $rosterId)
            ->where('respondent_type', 'user')
            ->where('user_id', $request->user()->id)
            ->with('criterion.awardType')
            ->first();

        abort_if(! $roster || $roster->hasResponded(), Response::HTTP_NOT_FOUND);

        return $roster;
    }

    public function show(Request $request, int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($request, $praiseSurveyRoster);

        $questions = PraiseSurveyQuestion::where('criterion_id', $roster->criterion_id)
            ->where('audience', $roster->questionsAudience())
            ->orderBy('sort_order')
            ->get();

        return Inertia::render('Rewards/MySurveys/Show', ['roster' => $roster, 'questions' => $questions]);
    }

    public function submit(Request $request, int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($request, $praiseSurveyRoster);

        $data = $request->validate([
            'item_scores' => 'required|array|min:1',
            'item_scores.*' => 'required|integer|min:1|max:5',
            'remarks' => 'nullable|string|max:2000',
        ]);

        $this->workflow->recordSurveyResponse($roster, $data['item_scores'], $data['remarks'] ?? null);

        return redirect()->route('rewards.my-surveys.index')->with('success', 'Survey submitted.');
    }
}
