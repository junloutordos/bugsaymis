<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\IncompleteTasksException;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TeacherEvaluationPeriodController extends Controller
{
    public function __construct(private PeriodService $periods) {}

    public function index()
    {
        $counts = Task::selectRaw("period_id, COUNT(*) as total, SUM(status IN ('submitted','excused')) as done")
            ->groupBy('period_id')->get()->keyBy('period_id');

        return Inertia::render('CID/TeacherEvaluation/Index', [
            'periods' => Period::with(['term:id,name', 'schoolYear:id,name'])->orderByDesc('id')->get()->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'status' => $p->status,
                'term' => $p->term?->name, 'school_year' => $p->schoolYear?->name,
                'opens_on' => $p->opens_on?->toDateString(), 'closes_on' => $p->closes_on?->toDateString(),
                'total' => (int) ($counts[$p->id]->total ?? 0), 'done' => (int) ($counts[$p->id]->done ?? 0),
            ]),
            'terms' => AcademicTerm::with('schoolYear:id,name')->orderByDesc('start_date')->get()
                ->map(fn ($t) => ['id' => $t->id, 'label' => ($t->schoolYear?->name ?? '').' — '.$t->name]),
            'forms' => Form::where('status', 'published')->orderByDesc('id')->get()
                ->map(fn ($f) => ['id' => $f->id, 'label' => "{$f->code} {$f->version}"]),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'academic_term_id' => 'required|integer|exists:academic_terms,id',
            'form_id' => 'required|integer|exists:teacher_eval_forms,id',
            'opens_on' => 'nullable|date',
            'closes_on' => 'nullable|date|after_or_equal:opens_on',
        ]);

        try {
            $period = $this->periods->create($data);
        } catch (\DomainException $e) {
            return back()->withErrors(['form_id' => $e->getMessage()]);
        }
        $this->audit('create', $period);

        return redirect()->route('cid.teacher-evaluations.show', $period)->with('success', 'Evaluation period created.');
    }

    public function show(Period $period)
    {
        $period->load(['term:id,name', 'schoolYear:id,name', 'form:id,code,version']);

        return Inertia::render('CID/TeacherEvaluation/Show', [
            'period' => [
                'id' => $period->id, 'name' => $period->name, 'status' => $period->status,
                'term' => $period->term?->name, 'school_year' => $period->schoolYear?->name,
                'form' => $period->form ? "{$period->form->code} {$period->form->version}" : null,
                'opens_on' => $period->opens_on?->toDateString(), 'closes_on' => $period->closes_on?->toDateString(),
                'campus_only' => (bool) $period->campus_only,
            ],
            'counts' => Task::where('period_id', $period->id)->selectRaw('status, COUNT(*) as n')
                ->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function update(Request $request, Period $period)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'opens_on' => 'nullable|date',
            'closes_on' => 'nullable|date|after_or_equal:opens_on',
        ]);

        try {
            $this->periods->update($period, $data);
        } catch (\DomainException $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }

        return back()->with('success', 'Period updated.');
    }

    /** Kill switch for the campus-network rule, e.g. when the campus ISP address changes. */
    public function campusOnly(Request $request, Period $period)
    {
        $data = $request->validate(['campus_only' => 'required|boolean']);
        abort_if($period->status === 'finalized', 422, 'A finalized period cannot be edited.');

        $period->update(['campus_only' => $data['campus_only']]);
        AuditLogger::log([
            'action' => 'teacher_eval.period.campus_only',
            'auditable_type' => Period::class,
            'auditable_id' => $period->id,
            'new_values' => ['campus_only' => (bool) $data['campus_only']],
        ]);

        return back()->with('success', $data['campus_only'] ? 'Evaluation now requires the campus network.' : 'Campus network requirement turned off for this period.');
    }

    public function open(Request $request, Period $period): JsonResponse
    {
        return $this->run('open', $period, fn () => $this->periods->open($period, $request->user()));
    }

    public function close(Request $request, Period $period): JsonResponse
    {
        return $this->run('close', $period, fn () => $this->periods->close($period, $request->user(), $request->boolean('force')));
    }

    public function reopen(Request $request, Period $period): JsonResponse
    {
        return $this->run('reopen', $period, fn () => $this->periods->reopen($period, $request->user()));
    }

    public function sync(Period $period): JsonResponse
    {
        return $this->run('sync', $period, fn () => $this->periods->sync($period));
    }

    public function finalize(Request $request, Period $period): JsonResponse
    {
        return $this->run('finalize', $period, fn () => $this->periods->finalize($period, $request->user()));
    }

    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $fn();
        } catch (IncompleteTasksException $e) {
            return response()->json(['message' => $e->getMessage(), 'incomplete' => $e->incomplete], 422);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit($action, $period);

        return response()->json(['ok' => true]);
    }

    private function audit(string $action, Period $period): void
    {
        AuditLogger::log([
            'action' => "teacher_eval.period.{$action}",
            'auditable_type' => Period::class,
            'auditable_id' => $period->id,
            'new_values' => ['status' => $period->fresh()?->status],
        ]);
    }
}
