<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\User;
use App\Services\PersonNameFormatter;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdmissionSlipPdfService
{
    public function __construct(private PersonNameFormatter $nameFormatter)
    {
    }

    public function renderHtml(AdmissionSlip $slip): string
    {
        $slip->loadMissing(['student', 'section', 'issuedBy', 'adviser']);

        $teacherIds = collect($slip->subjects_snapshot ?? [])->pluck('teacher_id')->unique()->filter();
        $teacherNames = User::whereIn('id', $teacherIds)->pluck('name', 'id');

        $subjects = collect($slip->subjects_snapshot ?? [])->map(fn ($row) => [
            'subject_name' => $row['subject_name'],
            'teacher_name' => $teacherNames->get($row['teacher_id']),
        ]);

        return view('homeroom-attendance.admission-slip-pdf', [
            'slip'          => $slip,
            'registrarName' => $slip->issuedBy ? $this->nameFormatter->formal($slip->issuedBy) : null,
            // Deliberately the plain User::name here (not PersonNameFormatter::formal(),
            // which upper-cases and reorders into "SURNAME FIRST M." — that convention
            // is reserved for the Registrar's own official signature line above; the
            // adviser/subject-teacher "Noted by" lines just need a readable name to
            // match against a physical signature, same as $teacherNames below).
            'adviserName'   => $slip->adviser?->name,
            'subjects'      => $subjects,
        ])->render();
    }

    public function render(AdmissionSlip $slip): StreamedResponse
    {
        $html = $this->renderHtml($slip);

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A5',
            'orientation'   => 'P',
            'margin_top'    => 8,
            'margin_bottom' => 8,
            'margin_left'   => 10,
            'margin_right'  => 10,
            'tempDir'       => sys_get_temp_dir(),
        ]);

        $mpdf->SetTitle('Class Admission Slip #'.$slip->id);
        $mpdf->WriteHTML($html);

        $pdfBytes = $mpdf->Output('', 'S');

        return new StreamedResponse(function () use ($pdfBytes) {
            echo $pdfBytes;
        }, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Class-Admission-Slip-'.$slip->id.'.pdf"',
            'Content-Length'      => strlen($pdfBytes),
        ]);
    }
}
