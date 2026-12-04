<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\User;
use App\Support\RenumberedUsers;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdmissionSlipPdfService
{
    public function __construct(
        private PersonNameFormatter $nameFormatter,
        private AdmissionSlipSigningService $signing,
        private DigitalSignatureService $signatureService,
    ) {
    }

    public function renderHtml(AdmissionSlip $slip): string
    {
        $slip->loadMissing(['student', 'section', 'issuedBy', 'adviser']);

        // The snapshot is signed content and keeps the ids of the day; translate for lookups.
        $rows = collect($slip->subjects_snapshot ?? [])->map(fn ($row) => ['teacher_id' => RenumberedUsers::current((int) $row['teacher_id'])] + $row);
        $teacherIds = $rows->pluck('teacher_id')->unique()->filter();
        $teacherNames = User::whereIn('id', $teacherIds)->pluck('name', 'id');

        $subjects = $rows->map(fn ($row) => [
            'subject_name' => $row['subject_name'],
            'teacher_name' => $teacherNames->get($row['teacher_id']),
            'teacher_id'   => (int) $row['teacher_id'],
        ]);

        // Digital signatures already on the slip: user id => ['image' => data URI, 'signed_at' => Carbon].
        $sigs = $this->signing->signaturesFor($slip)->map(fn ($sig) => [
            'image'     => $sig->signer ? $this->signatureService->getSignatureDataUri($sig->signer) : null,
            'signed_at' => $sig->signed_at,
        ]);

        // The Certified-by / Registrar lines name the unit head of each office (the person snapshotted on the
        // slip when it was issued, else the office's current head) so the printed name is who actually signs.
        $office = function (string $role) use ($slip) {
            $id = collect($slip->signers ?? [])->first(fn ($e) => in_array($role, $e['roles'] ?? [], true))['user_id']
                ?? $this->signing->officeHeadId($role);

            return $id ? User::find($id) : null;
        };
        $registrar = $office('registrar');
        $health = $office('health');
        $guidance = $office('guidance');

        // One slot per teacher (they sign a slip once, covering all their subjects), laid out two to a row so a
        // full name stays on one signature line. The row count follows the number of teachers; only the last
        // row is padded so the grid stays rectangular. With no teachers, one blank row is kept so the slip can
        // still be signed by hand.
        $teacherSlots = $subjects->filter(fn ($row) => $row['teacher_name'])
            ->groupBy('teacher_id')
            ->map(fn ($rows) => [
                'teacher_id'   => $rows->first()['teacher_id'],
                'teacher_name' => $rows->first()['teacher_name'],
                'subject_name' => $rows->pluck('subject_name')->unique()->implode(', '),
            ])
            ->values();
        $teacherGrid = $teacherSlots->chunk(2)->map(fn ($chunk) => $chunk->values()->pad(2, null));
        if ($teacherGrid->isEmpty()) {
            $teacherGrid = collect([collect([null, null])]);
        }

        return view('homeroom-attendance.admission-slip-pdf', [
            'slip'                  => $slip,
            'registrarName'         => $registrar ? $this->nameFormatter->formal($registrar) : null,
            'registrarId'           => $registrar?->id,
            'healthName'            => $health?->name,
            'healthId'              => $health?->id,
            'guidanceName'          => $guidance?->name,
            'guidanceId'            => $guidance?->id,
            'adviserId'             => $slip->adviser_id,
            'sigs'                  => $sigs,
            'sigFooter'             => $this->signatureService->documentFooter(AdmissionSlip::class, $slip->id),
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
