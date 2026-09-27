<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Services\Rewards\PraiseScoringService;
use App\Services\Rewards\PraiseSurveyRosterService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseSurveyRosterController extends Controller
{
    public function __construct(
        private PraiseSurveyRosterService $rosterService,
        private PraiseScoringService $scoring,
    ) {
    }

    public function index(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.evaluate');

        $praiseNomination->loadMissing(['awardType.criteria', 'nominee']);
        $schoolYear = $this->rosterService->resolveSchoolYear($praiseNomination);

        // Every manual_entry criterion needs roster management here -- not just the ones
        // carrying a participation_rule. Ethics has none (its completeness check is the
        // unchanged Phase 2 "both sources present" rule) but its roster (both the student
        // side and the teacher/AUH side) is still curated on this same page.
        $criteria = $praiseNomination->awardType->criteria
            ->filter(fn ($c) => $c->entryMode() === 'manual_entry')
            ->map(function (PraiseAwardCriterion $criterion) use ($praiseNomination, $schoolYear) {
                $roster = PraiseSurveyRoster::where('nomination_id', $praiseNomination->id)
                    ->where('criterion_id', $criterion->id)
                    ->with(['student', 'user'])
                    ->get();

                // Auto-derive applies to Teaching Effectiveness (untagged) and to Ethics'
                // student side specifically (tagged 'student' so an added row lands on the
                // right side of the 60/40 blend) -- both draw from the same nominee+school
                // year student population. Ethics' teacher/AUH side and every KaGADlingan
                // criterion have no derivable pool and are always added manually.
                $suggested = [];
                $suggestedRaterSource = null;
                $isTeachingEffectiveness = $criterion->label === 'Teaching Effectiveness';
                $isEthics = $criterion->scoringMethod() === 'weighted_source_average';

                if (($isTeachingEffectiveness || $isEthics) && $schoolYear && $praiseNomination->nominee) {
                    $suggested = $this->rosterService->suggestStudentRoster($praiseNomination->nominee, $schoolYear);
                    $suggestedRaterSource = $isEthics ? 'student' : null;
                }

                return [
                    'criterion' => $criterion,
                    'roster' => $roster,
                    'progress' => $this->scoring->rosterProgress($praiseNomination, $criterion),
                    'suggested_student_ids' => $suggested,
                    'suggested_rater_source' => $suggestedRaterSource,
                ];
            })
            ->values();

        return Inertia::render('Rewards/Surveys/Index', [
            'nomination' => $praiseNomination,
            'criteria' => $criteria,
            'school_year_resolved' => (bool) $schoolYear,
        ]);
    }

    public function storeRespondent(Request $request, PraiseNomination $praiseNomination, PraiseAwardCriterion $criterion)
    {
        $this->authorize('rewards.evaluate');

        $data = $request->validate([
            'respondent_type' => 'required|in:student,user',
            'student_id' => 'required_if:respondent_type,student|nullable|integer',
            'user_id' => 'required_if:respondent_type,user|nullable|exists:users,id',
            'rater_source' => 'nullable|string|max:100',
        ]);

        $this->rosterService->addRespondent($praiseNomination, $criterion, $data, $request->user());

        return back()->with('success', 'Respondent added.');
    }

    public function destroyRespondent(PraiseSurveyRoster $praiseSurveyRoster)
    {
        $this->authorize('rewards.evaluate');

        $this->rosterService->removeRespondent($praiseSurveyRoster);

        return back()->with('success', 'Respondent removed.');
    }
}
