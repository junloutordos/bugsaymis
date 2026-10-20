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

        // One signature slot per teacher+subject, laid out three to a row. The row count follows the
        // number of teachers; only the last row is padded so the grid stays rectangular. With no
        // teachers, one blank row is kept so the slip can still be signed by hand.
        $teacherSlots = $subjects->filter(fn ($row) => $row['teacher_name'])
            ->unique(fn ($row) => $row['teacher_name'].'|'.$row['subject_name'])
            ->values();
        $teacherGrid = $teacherSlots->chunk(3)->map(fn ($chunk) => $chunk->values()->pad(3, null));
        if ($teacherGrid->isEmpty()) {
            $teacherGrid = collect([collect([null, null, null])]);
        }

        return view('homeroom-attendance.admission-slip-pdf', [
            'slip'                  => $slip,
            'registrarName'         => ($registrar = $this->schoolRegistrar($slip)) ? $this->nameFormatter->formal($registrar) : null,
            // Deliberately the plain User::name here (not PersonNameFormatter::formal(),
            // which upper-cases and reorders into "SURNAME FIRST M." — that convention
            // is reserved for the Registrar's own official signature line above; the
            // adviser/subject-teacher "Noted by" lines just need a readable name to
            // match against a physical signature, same as $teacherNames below).
            'adviserName'           => $slip->adviser?->name,
            'subjects'              => $subjects,
            'teacherGrid'           => $teacherGrid,
            'slotCount'             => $teacherSlots->count(),
            // QMS form prints "M.I." only, not the full middle name.
            'studentMiddleInitial'  => $slip->student->middlename
                ? strtoupper(substr($slip->student->middlename, 0, 1)).'.'
                : null,
        ])->render();
    }

    /**
     * The person who signs as School Registrar. Slips are often issued from the shared
     * "Registrar's Office" account, whose name is not a signatory, so in that case fall back to
     * the active Registrar-role employee whose position is a Registrar rank (Registrar I, II...).
     */
    private function schoolRegistrar(AdmissionSlip $slip): ?User
    {
        $issuer = $slip->issuedBy;
        if ($issuer && ! $this->isOfficeAccount($issuer)) {
            return $issuer;
        }

        return User::where('status', 'active')
            ->whereHas('roles', fn ($q) => $q->where('name', 'Registrar'))
            ->where('position', 'like', 'Registrar %')
            ->orderBy('id')
            ->first() ?? $issuer;
    }

    private function isOfficeAccount(User $user): bool
    {
        return stripos($user->name, 'office') !== false || stripos((string) $user->position, "Registrar's Office") !== false;
    }

    public function render(AdmissionSlip $slip): StreamedResponse
    {
        $html = $this->renderHtml($slip);
        // Long teacher lists use the dense layout, which also needs thinner page margins to stay on one sheet.
        $dense = substr_count($html, 'class="copy dense"') > 0;

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'orientation'   => 'P',
            'margin_top'    => $dense ? 4 : 7,
            'margin_bottom' => $dense ? 4 : 7,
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
