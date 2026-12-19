<?php

namespace App\Http\Controllers\IHeat;

use App\Models\Division;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\IHeat\Signoff;
use App\Services\IHeat\AssessmentPresenter;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** The Hazard Allowance Committee's review queue and the review of one assessment. */
class ReviewController extends IHeatController
{
    public function __construct(private IHeatWorkflowService $flow, private AssessmentPresenter $presenter) {}

    public function index(Request $request)
    {
        $me    = Auth::user();
        $cycle = $request->filled('cycle') ? Cycle::find($request->integer('cycle')) : null;
        $cycle ??= Cycle::current() ?? Cycle::orderByDesc('opens_on')->orderByDesc('id')->first();

        $base = Assessment::query()
            ->when($cycle, fn ($q) => $q->where('cycle_id', $cycle->id), fn ($q) => $q->whereRaw('1 = 0'))
            ->where('status', '<>', Assessment::DRAFT)
            ->where('user_id', '<>', $me->id);

        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $rows = (clone $base)->with(['user:id,name,position,division_id', 'signoffs'])
            ->when(in_array($request->query('status'), Assessment::STATUSES, true), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('q'), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', '%'.$request->query('q').'%')))
            ->orderByRaw("case status when 'submitted' then 0 when 'under_review' then 1 when 'returned' then 2 else 3 end")
            ->orderByDesc('submitted_at')->limit(300)->get();

        $divisions = Division::whereIn('id', $rows->pluck('user.division_id')->filter()->unique())->pluck('division_name', 'id');

        return Inertia::render('IHeat/Review', [
            'abilities' => $this->abilities(),
            'cycle'     => $cycle ? ['id' => $cycle->id, 'name' => $cycle->name, 'open' => $cycle->isOpen()] : null,
            'cycles'    => Cycle::orderByDesc('opens_on')->orderByDesc('id')->get(['id', 'name']),
            'filters'   => ['status' => $request->query('status'), 'q' => $request->query('q')],
            'counts'    => array_merge(['all' => $counts->sum()], $counts->all()),
            'rows'      => $rows->map(function (Assessment $a) use ($me, $divisions) {
                $mine = $a->signoffs->firstWhere('user_id', $me->id);

                return [
                    'id' => $a->id, 'employee' => $a->user->name, 'position' => $a->user->position,
                    'division' => $divisions[$a->user->division_id] ?? null, 'workstation' => $a->workstation,
                    'declared_index' => $a->declared_index, 'final_index' => $a->final_index, 'category' => $a->category,
                    'status' => $a->status, 'submitted_at' => $a->submitted_at?->toIso8601String(),
                    'needs_me' => $a->status === Assessment::SUBMITTED || ($a->status === Assessment::UNDER_REVIEW && $mine?->decision === Signoff::PENDING),
                    'my_decision' => $mine?->decision,
                ];
            })->values(),
        ]);
    }

    public function show(Assessment $assessment)
    {
        $me = Auth::user();
        abort_if($assessment->status === Assessment::DRAFT, 404);
        abort_if($assessment->user_id === $me->id, 403, 'You cannot review your own assessment.');

        return Inertia::render('IHeat/ReviewShow', [
            'abilities'  => $this->abilities(),
            'assessment' => $this->presenter->forReviewer($assessment, $me),
        ]);
    }

    public function begin(Request $request, Assessment $assessment)
    {
        return $this->respond($request, fn () => $this->flow->beginReview($assessment, Auth::user()), 'Review started.');
    }

    public function adjust(Request $request, Assessment $assessment)
    {
        $data = $request->validate([
            'revision'  => 'required|integer',
            'component' => 'required|in:a,b,c,d,e',
            'value'     => 'required',
            'reason'    => 'required|string|min:5|max:1000',
        ]);
        $value = in_array($data['component'], ['b', 'e'], true) ? (array) $data['value'] : (int) $data['value'];

        return $this->respond($request, fn () => $this->flow->adjust($assessment, Auth::user(), (int) $data['revision'], $data['component'], $value, $data['reason']), 'Score adjusted. Everyone signs off again.');
    }

    public function decide(Request $request, Assessment $assessment)
    {
        $data = $request->validate([
            'revision'   => 'required|integer',
            'decision'   => 'required|in:approved,returned,declined',
            'remarks'    => 'nullable|string|max:2000',
            'comments'   => 'nullable|array',
            'comments.*' => 'nullable|string|max:1000',
            'pin'        => 'nullable|string|max:64',
        ]);

        return $this->respond($request, fn () => $this->flow->decide($assessment, Auth::user(), (int) $data['revision'], $data['decision'], $data['remarks'] ?? null, $data['comments'] ?? [], $data['pin'] ?? null),
            ['approved' => 'Your approval is recorded.', 'returned' => 'Returned to the employee.', 'declined' => 'Declined.'][$data['decision']]);
    }
}
