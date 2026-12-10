<?php

namespace App\Http\Controllers\WorkSubstitution;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkSubstitution\WorkSubstitutionPlan;
use App\Models\WorkSubstitution\WorkSubstitutionPlanPeriod;
use App\Services\DigitalSignatureService;
use App\Services\WorkSubstitution\WorkSubstitutionPlanPdfService;
use App\Services\WorkSubstitution\WorkSubstitutionPlanService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class WorkSubstitutionPlanController extends Controller
{
    public function __construct(
        private readonly WorkSubstitutionPlanService $service,
        private readonly DigitalSignatureService $signatures,
    ) {}

    // ── Lists ────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user = $request->user();
        $with = ['teacher:id,name', 'approver:id,name', 'periods.substitute:id,name'];

        $mine = WorkSubstitutionPlan::with($with)->where('teacher_id', $user->id)->latest()->limit(100)->get();

        $covering = WorkSubstitutionPlan::with($with)
            ->where('status', WorkSubstitutionPlan::STATUS_APPROVED)
            ->whereHas('periods', fn ($q) => $q->where('substitute_user_id', $user->id)->whereDate('date', '>=', today()->subDays(14)))
            ->latest('approved_at')->limit(100)->get();

        $toApprove = WorkSubstitutionPlan::with($with)
            ->where('status', WorkSubstitutionPlan::STATUS_SUBMITTED)
            ->when(! $user->isSuperAdmin(), fn ($q) => $q->where('approver_user_id', $user->id))
            ->oldest('submitted_at')->get();

        $all = ($user->isSuperAdmin() || $user->hasPermission('wsp.view_all'))
            ? WorkSubstitutionPlan::with($with)->latest()->limit(200)->get()
            : collect();

        return Inertia::render('WorkSubstitution/Index', [
            'mine' => $mine->map(fn ($p) => $this->summary($p, null, $user))->values(),
            'covering' => $covering->map(fn ($p) => $this->summary($p, $user->id))->values(),
            'toApprove' => $toApprove->map(fn ($p) => $this->summary($p))->values(),
            'all' => $all->map(fn ($p) => $this->summary($p))->values(),
            'canFile' => $user->isSuperAdmin() || $user->hasPermission('wsp.file'),
            'showAll' => $user->isSuperAdmin() || $user->hasPermission('wsp.view_all'),
        ]);
    }

    // ── Create / edit ────────────────────────────────────────────────────────

    public function create(Request $request)
    {
        $this->authorizeFile($request->user());

        return Inertia::render('WorkSubstitution/Form', $this->formProps(null));
    }

    public function edit(Request $request, WorkSubstitutionPlan $plan)
    {
        abort_unless($this->service->canEdit($plan, $request->user()), 403);

        return Inertia::render('WorkSubstitution/Form', $this->formProps($plan->load('periods')));
    }

    /** The teacher's classes on a date that overlap the absence window, for auto-fill. */
    public function candidates(Request $request)
    {
        $this->authorizeFile($request->user());
        $data = $request->validate([
            'date' => 'required|date',
            'from' => 'nullable|date_format:H:i',
            'to' => 'nullable|date_format:H:i',
        ]);

        return response()->json([
            'periods' => $this->service->candidatePeriods($request->user(), $data['date'], $data['from'] ?? null, $data['to'] ?? null),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeFile($request->user());
        $plan = $this->service->save($request->user(), $this->validated($request));

        return redirect()->route('work-substitution-plans.show', $plan)->with('success', 'Plan saved as a draft. Submit it when you are ready.');
    }

    public function update(Request $request, WorkSubstitutionPlan $plan)
    {
        abort_unless($this->service->canEdit($plan, $request->user()), 403);
        $plan = $this->service->save($request->user(), $this->validated($request), $plan);

        return redirect()->route('work-substitution-plans.show', $plan)->with('success', 'Plan updated.');
    }

    // ── Show / PDF ───────────────────────────────────────────────────────────

    public function show(Request $request, WorkSubstitutionPlan $plan)
    {
        $user = $request->user();
        abort_unless($this->service->canView($plan, $user), 403);
        $plan->load(['teacher:id,name,position', 'approver:id,name,position', 'periods.substitute:id,name', 'periods.classSchedule.subject:id,name']);

        $sigs = $this->service->signaturesFor($plan);

        return Inertia::render('WorkSubstitution/Show', [
            'plan' => $this->detail($plan, $user),
            'warnings' => $this->service->warnings($plan),
            'signatures' => collect($sigs)->map(fn ($s) => [
                'uri' => $s['uri'], 'name' => $s['name'], 'position' => $s['position'],
                'signed_at' => $s['signed_at']?->toISOString(),
            ])->all(),
            'can' => [
                'edit' => $this->service->canEdit($plan, $user),
                'approve' => $this->service->canApprove($plan, $user),
                'cancel' => $this->service->canCancel($plan, $user),
            ],
            'hasPin' => ! empty($user->signature_pin),
            // The PIN modal previews the signer's own signature; without it the modal wrongly says none is set.
            'signatureUri' => $this->signatures->getSignatureDataUri($user),
        ]);
    }

    public function pdf(Request $request, WorkSubstitutionPlan $plan, WorkSubstitutionPlanPdfService $pdf)
    {
        abort_unless($this->service->canView($plan, $request->user()), 403);

        return $pdf->stream($plan);
    }

    // ── Workflow ─────────────────────────────────────────────────────────────

    public function submit(Request $request, WorkSubstitutionPlan $plan)
    {
        $this->service->submit($plan, $request->user(), $request->input('pin'));

        return back()->with('success', 'Plan signed and sent to your supervisor for approval.');
    }

    public function approve(Request $request, WorkSubstitutionPlan $plan)
    {
        $this->service->approve($plan, $request->user(), $request->input('pin'));

        return back()->with('success', 'Plan approved and signed. The substitutes have been notified.');
    }

    public function returnPlan(Request $request, WorkSubstitutionPlan $plan)
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);
        $this->service->returnToTeacher($plan, $request->user(), $data['reason']);

        return back()->with('success', 'Plan returned to the teacher.');
    }

    public function cancel(Request $request, WorkSubstitutionPlan $plan)
    {
        $this->service->cancel($plan, $request->user());

        return back()->with('success', 'Plan cancelled.');
    }

    public function accomplished(Request $request, WorkSubstitutionPlanPeriod $period)
    {
        $data = $request->validate([
            'accomplished' => 'required|boolean',
            'remarks' => 'nullable|string|max:1000',
        ]);
        $this->service->markAccomplished($period, $request->user(), (bool) $data['accomplished'], $data['remarks'] ?? null);

        return back()->with('success', 'Updated.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function authorizeFile(User $user): void
    {
        abort_unless($user->isSuperAdmin() || $user->hasPermission('wsp.file'), 403);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'reason' => 'required|string|max:255',
            'periods' => 'required|array|min:1|max:40',
            'periods.*.date' => 'required|date',
            'periods.*.class_schedule_id' => 'nullable|integer',
            'periods.*.alp_program_cycle_id' => 'nullable|integer',
            'periods.*.section_label' => 'nullable|string|max:120',
            'periods.*.room_label' => 'nullable|string|max:120',
            'periods.*.start_time' => 'required|date_format:H:i',
            'periods.*.end_time' => 'required|date_format:H:i',
            'periods.*.substitute_user_id' => 'required|integer',
            'periods.*.activities' => 'required|string|max:2000',
            'periods.*.expected_output' => 'required|string|max:2000',
        ]);
    }

    private function formProps(?WorkSubstitutionPlan $plan): array
    {
        return [
            'plan' => $plan ? [
                'id' => $plan->id,
                'reason' => $plan->reason,
                'status' => $plan->status,
                'returned_reason' => $plan->returned_reason,
                'periods' => $plan->periods->map(fn ($p) => [
                    'date' => $p->date->toDateString(),
                    'class_schedule_id' => $p->class_schedule_id,
                    'alp_program_cycle_id' => $p->alp_program_cycle_id,
                    'section_label' => $p->section_label,
                    'room_label' => $p->room_label,
                    'start_time' => substr((string) $p->start_time, 0, 5),
                    'end_time' => substr((string) $p->end_time, 0, 5),
                    'substitute_user_id' => $p->substitute_user_id,
                    'activities' => $p->activities,
                    'expected_output' => $p->expected_output,
                ])->values(),
            ] : null,
            'substitutes' => $this->service->substitutePool()->orderBy('name')->get(['id', 'name', 'position']),
            'earliestDate' => today()->subDays(WorkSubstitutionPlanService::BACKDATE_DAYS)->toDateString(),
        ];
    }

    private function summary(WorkSubstitutionPlan $p, ?int $forSubstitute = null, ?User $viewer = null): array
    {
        $periods = $forSubstitute ? $p->periods->where('substitute_user_id', $forSubstitute) : $p->periods;

        return [
            'id' => $p->id,
            'teacher' => $p->teacher?->name,
            'reason' => $p->reason,
            'status' => $p->status,
            // Lets the list offer Edit directly on a draft/returned row, without opening the plan first.
            'can_edit' => $viewer ? $this->service->canEdit($p, $viewer) : false,
            'approver' => $p->approver?->name,
            'dates' => $periods->pluck('date')->map(fn ($d) => $d->toDateString())->unique()->values(),
            'period_count' => $periods->count(),
            'substitutes' => $p->periods->pluck('substitute.name')->unique()->values(),
            'submitted_at' => $p->submitted_at?->toISOString(),
            'created_at' => $p->created_at?->toISOString(),
        ];
    }

    private function detail(WorkSubstitutionPlan $p, User $user): array
    {
        return [
            'id' => $p->id,
            'teacher' => ['id' => $p->teacher_id, 'name' => $p->teacher?->name, 'position' => $p->teacher?->position],
            'reason' => $p->reason,
            'status' => $p->status,
            'approver' => $p->approver ? ['name' => $p->approver->name, 'position' => $p->approver_position ?: $p->approver->position] : null,
            'submitted_at' => $p->submitted_at?->toISOString(),
            'approved_at' => $p->approved_at?->toISOString(),
            'returned_reason' => $p->returned_reason,
            'returned_at' => $p->returned_at?->toISOString(),
            'periods' => $p->periods->map(fn ($x) => [
                'id' => $x->id,
                'date' => $x->date->toDateString(),
                'section_label' => $x->section_label,
                'subject' => $x->classSchedule?->subject?->name,
                'room_label' => $x->room_label,
                'start_time' => substr((string) $x->start_time, 0, 5),
                'end_time' => substr((string) $x->end_time, 0, 5),
                'substitute' => $x->substitute?->name,
                'activities' => $x->activities,
                'expected_output' => $x->expected_output,
                'accomplished' => $x->accomplished,
                'remarks' => $x->remarks,
                'can_mark' => $this->service->canMarkAccomplished($x->setRelation('plan', $p), $user),
                'tappable' => $x->class_schedule_id !== null,
                'is_alp' => $x->alp_program_cycle_id !== null,
            ])->values(),
        ];
    }
}
