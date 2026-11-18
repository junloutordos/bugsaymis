<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class TeacherEvaluationReportController extends Controller
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(private ReportService $reports) {}

    public function result(Period $period, Result $result): Response
    {
        abort_unless($result->period_id === $period->id, 404);

        return $this->pdf('result', $period, $this->reports->resultSheetPdf($result, false), 'evaluation-result-'.$result->id);
    }

    public function summary(Period $period, User $teacher): Response
    {
        return $this->pdf('summary', $period, $this->reports->teacherPacketPdf($period, $teacher, false), 'evaluation-'.Str::slug($teacher->name));
    }

    public function consolidated(Request $request, Period $period, string $format): Response
    {
        return $format === 'xlsx'
            ? $this->xlsx('consolidated', $period, $this->reports->consolidatedXlsx($period, null, false), 'consolidated-evaluation')
            : $this->pdf('consolidated', $period, $this->reports->consolidatedPdf($period, null, false, $request->boolean('comments')), 'consolidated-evaluation');
    }

    public function summaryXlsx(Period $period): Response
    {
        return $this->xlsx('summary-xlsx', $period, $this->reports->summaryXlsx($period, null, false), 'evaluation-summary');
    }

    public function completion(Period $period, string $format): Response
    {
        return $format === 'xlsx'
            ? $this->xlsx('completion', $period, $this->reports->completionXlsx($period), 'evaluation-completion')
            : $this->pdf('completion', $period, $this->reports->completionPdf($period), 'evaluation-completion');
    }

    private function pdf(string $kind, Period $period, string $bytes, string $name): Response
    {
        $this->audit($kind, $period);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$name}.pdf\""]);
    }

    private function xlsx(string $kind, Period $period, string $bytes, string $name): Response
    {
        $this->audit($kind, $period);

        return response($bytes, 200, ['Content-Type' => self::XLSX, 'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\""]);
    }

    private function audit(string $kind, Period $period): void
    {
        AuditLogger::log(['action' => "teacher_eval.report.{$kind}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);
    }
}
