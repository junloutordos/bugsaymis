<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\Office;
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

        // One signature slot per teacher+subject, laid out two to a row, so a full name stays on one signature line. The row count follows the
        // number of teachers; only the last row is padded so the grid stays rectangular. With no
        // teachers, one blank row is kept so the slip can still be signed by hand.
        $teacherSlots = $subjects->filter(fn ($row) => $row['teacher_name'])
            ->unique(fn ($row) => $row['teacher_name'].'|'.$row['subject_name'])
            ->values();
        $teacherGrid = $teacherSlots->chunk(2)->map(fn ($chunk) => $chunk->values()->pad(2, null));
        if ($teacherGrid->isEmpty()) {
            $teacherGrid = collect([collect([null, null])]);
        }

        return view('homeroom-attendance.admission-slip-pdf', [
            'slip'                  => $slip,
            'registrarName'         => ($registrar = $this->schoolRegistrar()) ? $this->nameFormatter->formal($registrar) : null,
            // Deliberately the plain User::name here (not PersonNameFormatter::formal(),
            // which upper-cases and reorders into "SURNAME FIRST M." — that convention
            // is reserved for the Registrar's own official signature line above; the
            // adviser/subject-teacher "Noted by" lines just need a readable name to
            // match against a physical signature, same as $teacherNames below).
            'adviserName'           => $slip->adviser?->name,
            'subjects'              => $subjects,
            'teacherGrid'           => $teacherGrid,
            // QMS form prints "M.I." only, not the full middle name.
            'studentMiddleInitial'  => $slip->student->middlename
                ? strtoupper(substr($slip->student->middlename, 0, 1)).'.'
                : null,
        ])->render();
    }

    /**
     * The School Registrar is whoever Data Management → Offices names as unit head of the "Registrar Unit",
     * not the account that issued the slip (often the shared Registrar's Office login).
     */
    private function schoolRegistrar(): ?User
    {
        $headId = Office::where('name', 'Registrar Unit')->value('unit_head');

        return $headId ? User::find($headId) : null;
    }

    public function render(AdmissionSlip $slip): StreamedResponse
    {
        $html = $this->renderHtml($slip);

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'orientation'   => 'P',
            'margin_top'    => 7,
            'margin_bottom' => 7,
            'margin_left'   => 9,
            'margin_right'  => 9,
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
