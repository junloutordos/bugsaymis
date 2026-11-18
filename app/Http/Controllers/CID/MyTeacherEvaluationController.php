<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\FollowUpPresenter;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;

class MyTeacherEvaluationController extends Controller
{
    public function __construct(private ReportService $reports, private FollowUpPresenter $presenter) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $periods = Period::whereHas('results', fn ($q) => $q->where('teacher_id', $user->id)->whereNotNull('released_at'))
            ->orderByDesc('id')->get()
            ->map(function (Period $p) use ($user) {
                $summary = $this->reports->teacherSummaryData($p, $user, true);
                $released = Result::where('period_id', $p->id)->where('teacher_id', $user->id)->whereNotNull('released_at');

                return [
                    'version' => (int) (clone $released)->max('release_version'),
                    'is_new' => (clone $released)->where('released_at', '>=', now()->subDays(14))->exists(),
                    'id' => $p->id, 'name' => $p->name, 'range' => $this->reports->dateRange($p),
                    'overall' => $summary['overall'], 'subjects' => count($summary['rows']),
                ];
            })->values();

        return Inertia::render('CID/TeacherEvaluation/MyEvaluations', ['periods' => $periods]);
    }

    public function show(Request $request, Period $period)
    {
        $user = $request->user();
        $results = $this->released($period, $user->id);
        $summary = $this->reports->teacherSummaryData($period, $user, true);
        $signature = $this->reports->signatureLine($summary['release_signatures']);
        unset($summary['release_signatures']); // the full block carries a QR and a signature image: PDF only

        return Inertia::render('CID/TeacherEvaluation/MyEvaluation', [
            'period' => ['id' => $period->id, 'name' => $period->name, 'range' => $this->reports->dateRange($period)],
            'summary' => $summary,
            'release_signature' => $signature,
            'sheets' => $results->map(function ($r) {
                $sheet = $this->reports->resultSheetData($r, true);
                unset($sheet['release_signature']); // PDF only: carries the signature image and a QR

                return $sheet;
            })->values(),
            'followup' => $this->presenter->detail($period, $user, $user),
        ]);
    }

    public function pdf(Request $request, Period $period): Response
    {
        $user = $request->user();
        $this->released($period, $user->id);
        AuditLogger::log(['action' => 'teacher_eval.report.own_packet', 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response($this->reports->teacherPacketPdf($period, $user, true), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="teaching-performance-evaluation.pdf"',
        ]);
    }

    private function released(Period $period, int $teacherId)
    {
        $results = Result::where('period_id', $period->id)->where('teacher_id', $teacherId)
            ->whereNotNull('released_at')->with('subject:id,name')->get()->sortBy(fn ($r) => $r->subject?->name);
        abort_if($results->isEmpty(), 404);

        return $results;
    }
}
