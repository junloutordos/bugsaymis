<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ReportService;
use App\Services\TeacherEvaluation\ScoringService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;

class UnitTeacherEvaluationController extends Controller
{
    public function __construct(
        private ReportService $reports,
        private UnitResolver $units,
        private ScoringService $scoring,
    ) {}

    public function index()
    {
        return Inertia::render('CID/TeacherEvaluation/UnitResults', [
            'periods' => $this->periods(), 'selected' => null, 'data' => null, 'unit_mean' => null, 'stats' => null, 'release_signature' => null,
        ]);
    }

    public function show(Request $request, Period $period)
    {
        $data = $this->reports->consolidatedData($period, $request->user(), true);
        $signature = $this->reports->signatureLine($data['release_signatures']);
        unset($data['release_signatures']); // the full block carries a QR and a signature image: PDF only
        $rows = collect($data['units'])->flatMap(fn ($u) => $u['rows']);
        $teacherIds = $rows->pluck('teacher_id')->unique()->all();
        $conferenceStatus = \App\Models\TeacherEvaluation\Conference::where('period_id', $period->id)->whereIn('teacher_id', $teacherIds)->pluck('status', 'teacher_id');
        $planStatus = \App\Models\TeacherEvaluation\ImprovementPlan::where('period_id', $period->id)->whereIn('teacher_id', $teacherIds)->pluck('status', 'teacher_id');

        return Inertia::render('CID/TeacherEvaluation/UnitResults', [
            'periods' => $this->periods(),
            'selected' => ['id' => $period->id, 'name' => $period->name],
            'data' => $data,
            'release_signature' => $signature,
            'followups' => collect($teacherIds)->mapWithKeys(fn ($id) => [$id => [
                'conference_status' => $conferenceStatus[$id] ?? null,
                'plan_status' => $planStatus[$id] ?? null,
            ]]),
            'stats' => $this->reports->unitReleaseStats($period, array_map('intval', $teacherIds)) + [
                'followup_held' => $conferenceStatus->filter(fn ($st) => $st === 'held')->count(),
                'followup_total' => count($teacherIds),
            ],
            'unit_mean' => $this->scoring->round($this->scoring->weightedOverall(
                $rows->filter(fn ($r) => $r['gwa'] !== null)->map(fn ($r) => ['mean' => $r['gwa'], 'weight' => $r['respondents']])->all()
            )),
        ]);
    }

    public function result(Request $request, Period $period, Result $result): Response
    {
        abort_unless($result->period_id === $period->id && $result->isReleased(), 404);
        $result->loadMissing('teacher');
        abort_unless($result->teacher && $this->units->isInUnitOf($request->user(), $result->teacher), 403);
        $this->audit('unit_result', $period);

        return $this->pdf($this->reports->resultSheetPdf($result, true), 'evaluation-result-'.$result->id);
    }

    public function consolidated(Request $request, Period $period): Response
    {
        $this->audit('unit_consolidated', $period);

        return $this->pdf($this->reports->consolidatedPdf($period, $request->user(), true, $request->boolean('comments')), 'unit-evaluation-summary');
    }

    private function periods()
    {
        return Period::whereHas('results', fn ($q) => $q->whereNotNull('released_at'))->orderByDesc('id')->get(['id', 'name']);
    }

    private function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$name}.pdf\""]);
    }

    private function audit(string $kind, Period $period): void
    {
        AuditLogger::log(['action' => "teacher_eval.report.{$kind}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);
    }
}
