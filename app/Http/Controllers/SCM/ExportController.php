<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use App\Services\SCM\ScmSigningService;
use DomainException;
use Illuminate\Http\Request;

class ExportController extends Controller
{
    public function __construct(private ScmAccess $access, private ScmPacketService $packets, private ScmSigningService $signing)
    {
    }

    public function pdf(Request $request, ScmPacket $packet, ScmPdfService $pdf, ?string $docKey = null)
    {
        $vm = $this->viewModel($request, $packet, $docKey);
        $bytes = $pdf->render($vm, $docKey, $this->signing->printData($packet), $this->signing->footer($packet), $this->signing->teacherRoster($packet));

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($vm, $docKey ?? 'packet').'.pdf"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    /** The Academic Performance Forms: every low-grade student/subject, or one when student_id + subject_key are given. */
    public function forms(Request $request, ScmPacket $packet, ScmPdfService $pdf)
    {
        $vm = $this->viewModel($request, $packet);
        $only = $request->validate(['student_id' => ['nullable', 'integer'], 'subject_key' => ['nullable', 'string', 'max:80']]);
        $bytes = $pdf->renderForms($vm, $only['student_id'] ?? null, $only['subject_key'] ?? null, $this->signing->printData($packet), $this->signing->footer($packet));

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($vm, 'academic-performance-forms').'.pdf"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    public function xlsx(Request $request, ScmPacket $packet, \App\Services\SCM\ScmExcelService $excel)
    {
        $vm = $this->viewModel($request, $packet);
        $path = $excel->build($vm);

        return response()->download($path, $this->filename($vm, 'workbook').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** A subject teacher on the packet may read the Summary of Grading Sheet they are asked to sign — nothing else. */
    private function viewModel(Request $request, ScmPacket $packet, ?string $docKey = null): array
    {
        $teacherReading = $docKey === 'grading_sheet' && $this->signing->isRosterTeacher($request->user(), $packet);
        abort_unless($teacherReading || $this->access->canViewSection($request->user(), $packet->section_id, $packet->school_year_id), 403);

        try {
            return $this->packets->viewModel($packet);
        } catch (DomainException $e) {
            abort(422, $e->getMessage());
        }
    }

    private function filename(array $vm, string $suffix): string
    {
        $slug = fn (string $s) => trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-');

        return 'SCM_G'.$vm['meta']['level'].'-'.$slug($vm['meta']['section']).'_Q'.$vm['meta']['quarter'].'_'.$slug($vm['meta']['school_year']).'_'.$suffix;
    }
}
