<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\User;
use App\Services\Rewards\PraisePdfService;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class PraiseNominationController extends Controller
{
    public function __construct(
        private PraiseWorkflowService $workflow,
        private PraisePdfService $pdf,
        private \App\Services\Rewards\PraiseExtraFieldsValidationService $extraFieldsRules,
    ) {
    }

    public function index(Request $request)
    {
        $this->authorize('rewards.view');

        $query = PraiseNomination::with(['awardType', 'nominee', 'nominator'])
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('award_type_id')) {
            $query->where('award_type_id', $request->award_type_id);
        }

        return Inertia::render('Rewards/Nominations/Index', [
            'nominations' => $query->paginate(\App\Support\PerPage::resolve(20))->withQueryString(),
            'awardTypes' => PraiseAwardType::where('is_active', true)->orderBy('name')->get(),
            'filters' => $request->only(['status', 'award_type_id']),
        ]);
    }

    public function show(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $praiseNomination->load([
            'awardType.criteria', 'nominee', 'nominator',
            'criterionScores.criterion', 'criterionScores.rater',
            'reward', 'logs.actor',
        ]);

        // Never expose an individual student's survey score/comment to a reviewer -- only
        // the aggregate (criterion_averages/weighted_total below) reflects survey-collected
        // criteria. Staff-sourced rows (rater_id set) are unaffected and remain fully
        // attributed, matching how committee scoring has always displayed.
        $praiseNomination->setRelation(
            'criterionScores',
            $praiseNomination->criterionScores->whereNull('rater_student_id')->values()
        );

        $scoring = app(\App\Services\Rewards\PraiseScoringService::class);
        $praiseNomination->criterion_averages = $scoring->criterionAverages($praiseNomination);
        $praiseNomination->weighted_total = $praiseNomination->awardType->scoring_mode === 'scored'
            ? $scoring->weightedTotal($praiseNomination)
            : null;

        return Inertia::render('Rewards/Nominations/Show', ['nomination' => $praiseNomination]);
    }

    public function downloadPdf(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $path = $this->pdf->generate($praiseNomination);

        return redirect(Storage::disk('s3')->temporaryUrl($path, now()->addMinutes(5)));
    }

    public function create()
    {
        $this->authorize('rewards.nominate');

        return Inertia::render('Rewards/Nominations/Create', [
            'awardTypes' => PraiseAwardType::where('is_active', true)->with('criteria')->orderBy('name')->get(),
            'employees' => User::employees()->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('rewards.nominate');

        $awardType = PraiseAwardType::findOrFail($request->input('award_type_id'));

        $data = $request->validate(array_merge([
            'award_type_id' => 'required|exists:praise_award_types,id',
            'nominee_id' => 'nullable|exists:users,id',
            'team_members' => 'nullable|array',
            'team_members.*' => 'string|max:255',
            'narrative_fields' => 'nullable|array',
            'extra_fields' => 'nullable|array',
            'period' => 'nullable|string|max:50',
            'supporting_documents' => 'nullable|array',
            'supporting_documents.*' => 'string',
            'clearance_attested' => 'boolean',
            'cash_advance_attested' => 'boolean',
        ], $this->extraFieldsRules->rulesFor($awardType->code)));

        $this->workflow->submit($data, $request->user());

        return redirect()->route('rewards.nominations.index')->with('success', 'Nomination submitted successfully.');
    }

    public function screen(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.evaluate');

        $data = $request->validate([
            'decision' => 'required|in:pass,fail',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->screen($praiseNomination, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Nomination screened.');
    }

    public function destroy(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.manage');

        $praiseNomination->delete();

        return redirect()->route('rewards.nominations.index')->with('success', 'Nomination deleted.');
    }

    public function myNominations(Request $request)
    {
        $user = $request->user();

        $nominations = PraiseNomination::with(['awardType', 'nominee'])
            ->where(function ($q) use ($user) {
                $q->where('nominee_id', $user->id)->orWhere('nominated_by', $user->id);
            })
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Rewards/MyRecognitions/Index', ['nominations' => $nominations]);
    }
}
