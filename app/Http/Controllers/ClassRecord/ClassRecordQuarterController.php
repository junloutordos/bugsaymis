<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Services\ClassRecord\QuarterRosterSeeder;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\StanineLookup;
use App\Services\ClassRecord\ClassRecordCsvExportService;
use App\Services\ClassRecord\ClassRecordExcelService;
use App\Services\ClassRecord\ClassRecordMonitorScopeService;
use App\Services\ClassRecord\ClassRecordPdfService;
use App\Services\ClassRecord\ClassRecordQuarterGradesService;
use App\Services\ClassRecord\GradeComputationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ClassRecordQuarterController extends Controller
{
    public function __construct(
        private readonly GradeComputationService $grader,
        private readonly ClassRecordExcelService $excelService,
        private readonly ClassRecordPdfService $pdfService,
        private readonly ClassRecordMonitorScopeService $monitorScope,
        private readonly ClassRecordQuarterGradesService $quarterGrades,
        private readonly ClassRecordCsvExportService $csvExport,
    ) {}

    private function isAdmin(): bool
    {
        return Auth::user()->hasPermission('class-records.admin');
    }

    /** Read-only access: admin, the owning teacher, or a scoped monitor (CID Chief / AUH). */
    private function canView(ClassRecord $classRecord): bool
    {
        return $classRecord->canView(Auth::user())
            || $this->monitorScope->canView(Auth::user(), $classRecord);
    }

    private function resolveQuarter(ClassRecord $classRecord, int $q): ClassRecordQuarter
    {
        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');

        return app(QuarterRosterSeeder::class)->resolve($classRecord, $q);
    }

    // ── GET /class-records/{classRecord}/quarters/{q} ─────────────────────────

    public function show(ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user()), 403);

        $quarter = $this->resolveQuarter($classRecord, $q);
        $quarter->load([
            'assessments.gradingCategory',
            'students',
        ]);

        return response()->json($quarter);
    }

    // ── POST /class-records/{classRecord}/quarters/{q}/lock ───────────────────

    public function lock(ClassRecord $classRecord, int $q): JsonResponse
    {
        return response()->json(['message' => 'Quarters now lock automatically when they are submitted for approval.'], 410);
    }

    // ── POST /class-records/{classRecord}/quarters/{q}/unlock ─────────────────
    // Admin emergency unlock only; teachers file an unlock request instead.

    public function unlock(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($this->isAdmin(), 403, 'Only administrators can unlock a quarter directly.');
        $request->validate(['reason' => 'required|string|min:1|max:1000', 'pin' => 'nullable|string']);

        app(\App\Services\ClassRecord\QuarterApprovalService::class)
            ->emergencyUnlock($classRecord, $q, Auth::user(), (string) $request->input('reason'), $request->input('pin'));

        return response()->json(['message' => "Quarter {$q} unlocked."]);
    }

    // ── PUT /class-records/{classRecord}/quarters/{q}/grading-option ──────────

    public function setGradingOption(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($classRecord->canEditSetup(Auth::user()), 403);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $data = $request->validate([
            'grading_option_id' => 'required|integer|exists:grading_options,id',
        ]);

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_if($quarter->is_locked, 403, 'Quarter is locked. Unlock it before changing the grading option.');

        $option = GradingOption::findOrFail($data['grading_option_id']);
        abort_unless($option->is_active, 422, 'Select an active grading option.');
        abort_unless($option->appliesToQuarter($q), 422, "This grading option does not apply to Quarter {$q}.");

        // Changing the option re-defines the categories that assessments/scores
        // hang off — block while this quarter still has real work (a plotted
        // date or an entered score) so nothing is silently orphaned. Blank
        // placeholder rows (no date, no scores) carry nothing and are cleared.
        $assessments = ClassRecordAssessment::with('dates')
            ->where('class_record_quarter_id', $quarter->id)
            ->get();
        $scored = ClassRecordScore::whereIn('class_record_assessment_id', $assessments->pluck('id'))
            ->whereNotNull('score')
            ->pluck('class_record_assessment_id')
            ->flip();
        $blank = $assessments->reject(
            fn ($a) => $scored->has($a->id) || $a->activityDateStrings()->isNotEmpty()
        );

        abort_if(
            $blank->count() < $assessments->count(),
            422,
            'This quarter already has plotted or scored assessments under the current grading option. Clear this quarter\'s assessments before changing its grading option.',
        );

        DB::transaction(function () use ($blank, $quarter, $option) {
            ClassRecordAssessment::whereIn('id', $blank->pluck('id'))->delete();
            $quarter->update(['grading_option_id' => $option->id]);
        });

        if ($classRecord->isCoordinatorOnly(Auth::user())) {
            app(\App\Services\ClassRecord\CoordinatorSetupAudit::class)->record(
                $classRecord, Auth::user(), "Q{$q}: grading option changed to \"{$option->name}\"", $q,
            );
        }

        return response()->json([
            'message' => "Quarter {$q} grading option updated.",
            'data' => $quarter->fresh()->load('gradingOption.categories'),
        ]);
    }

    // ── GET /class-records/{classRecord}/quarters/{q}/grades ──────────────────

    public function grades(ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($this->canView($classRecord), 403);
        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');

        return response()->json($this->quarterGrades->compute($classRecord, $q));
    }

    // ── GET /class-records/{cr}/quarters/{q}/export ───────────────────────────

    public function exportQuarter(ClassRecord $classRecord, int $q): BinaryFileResponse
    {
        abort_unless($this->canView($classRecord), 403);
        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');

        $classRecord->loadMissing([
            'gradingOption.categories',
            'quarters.assessments.gradingCategory',
            'quarters.students',
        ]);

        $tempFile = $this->excelService->exportQuarter($classRecord, $q);
        $filename = $this->buildFilename($classRecord, $q);

        return response()->download($tempFile, $filename)->deleteFileAfterSend(true);
    }

    // ── GET /class-records/{cr}/quarters/{q}/export-csv ───────────────────────

    /** CSV for the PSHS system — the teachers on the record (or an admin) only, approved quarters only. */
    public function exportCsv(ClassRecord $classRecord, int $q): Response
    {
        abort_unless($classRecord->canEdit(Auth::user()), 403);
        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');

        $file = $this->csvExport->build($classRecord, $q);

        return response($file['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
        ]);
    }

    // ── GET /class-records/{cr}/export ────────────────────────────────────────

    public function exportAll(ClassRecord $classRecord): BinaryFileResponse
    {
        abort_unless($this->canView($classRecord), 403);

        $classRecord->loadMissing([
            'gradingOption.categories',
            'quarters.assessments.gradingCategory',
            'quarters.students',
        ]);

        $tempFile = $this->excelService->exportAll($classRecord);
        $filename = $this->buildFilename($classRecord);

        return response()->download($tempFile, $filename)->deleteFileAfterSend(true);
    }

    // ── GET /class-records/{cr}/quarters/{q}/pdf ──────────────────────────────

    public function exportPdf(ClassRecord $classRecord, int $q): Response
    {
        abort_unless($this->canView($classRecord), 403);
        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');

        $classRecord->load(['teacher:id,name,position', 'gradingOption.categories']);

        // Quarter rows are created lazily when a quarter is first opened.
        abort_unless(
            ClassRecordQuarter::where('class_record_id', $classRecord->id)->where('quarter', $q)->exists(),
            422,
            "Quarter {$q} has no data yet — open it and add students and assessments first.",
        );

        $pdfBytes = $this->pdfService->exportQuarter($classRecord, $q);

        $subject = preg_replace('/[^A-Za-z0-9_-]/', '_', $classRecord->subject_name);
        $section = preg_replace('/[^A-Za-z0-9_-]/', '_', $classRecord->year_level_section);
        $sy = str_replace('-', '_', $classRecord->school_year);
        $filename = "{$subject}_{$section}_Q{$q}_{$sy}.pdf";

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    private function buildFilename(ClassRecord $classRecord, ?int $quarter = null): string
    {
        $subject = preg_replace('/[^A-Za-z0-9_-]/', '_', $classRecord->subject_name);
        $section = preg_replace('/[^A-Za-z0-9_-]/', '_', $classRecord->year_level_section);
        $sy = str_replace('-', '_', $classRecord->school_year);
        $qPart = $quarter ? "_Q{$quarter}" : '_All';

        return "{$subject}_{$section}{$qPart}_{$sy}.xlsx";
    }
}
