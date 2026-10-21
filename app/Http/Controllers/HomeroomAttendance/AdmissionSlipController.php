<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\RosterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdmissionSlipController extends Controller
{
    /** Extension → Content-Type allowlist for supporting documents — no SVG/HTML, ever. */
    private const DOCUMENT_TYPES = AdmissionSlipDocumentStore::TYPES;

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipPdfService $pdf,
        private RosterService $roster,
        private AdmissionSlipRequestService $requestService,
    ) {
    }

    // ── GET /homeroom-attendance/admission-slips ───────────────────────────────

    public function index(Request $request)
    {
        $sectionId = $request->query('section') ? (int) $request->query('section') : null;
        $sy = $this->roster->currentSchoolYear();

        $sections = Section::where('school_year_id', $sy->id)
            ->where('is_active', true)
            ->where('sectionname', 'not like', 'SCI-%')
            ->where('sectionname', 'not like', 'ELEC-%')
            ->orderBy('levelid')->orderBy('sectionname')
            ->get(['id', 'sectionname', 'levelid']);

        $pending = $sectionId ? $this->slips->pending($sectionId) : collect();

        $issued = $sectionId
            ? AdmissionSlip::where('section_id', $sectionId)
                ->with('student')
                ->latest('issued_at')
                ->get()
            : collect();

        $requests = $sectionId
            ? AdmissionSlipRequest::pending()->where('section_id', $sectionId)->with('student')->oldest()->get()
                ->map(fn (AdmissionSlipRequest $r) => [
                    'id' => $r->id,
                    'student_name' => $r->student ? trim("{$r->student->lastname}, {$r->student->firstname}") : 'Unknown Student',
                    'reason' => $r->reason,
                    'attachment_type' => $r->attachment_type,
                    'attachment_type_label' => AdmissionSlip::ATTACHMENT_TYPE_LABELS[$r->attachment_type] ?? null,
                    'document_url' => $r->supporting_document_path ? route('homeroom-attendance.admission-slip-requests.document', $r) : null,
                    'created_at' => $r->created_at?->toDateString(),
                    'items' => collect($r->items)->map(fn ($i) => [
                        'date' => $i['date'],
                        'label' => AdmissionSlip::INFRACTION_TYPE_LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                    ])->values(),
                    'runs' => $this->requestService->reviewRuns($r, AdmissionSlip::INFRACTION_TYPE_LABELS),
                ])->values()
            : collect();

        return Inertia::render('HomeroomAttendance/AdmissionSlips/Index', [
            'sections'  => $sections,
            'requests'  => $requests,
            'sectionId' => $sectionId,
            'pending'   => $pending->map(fn ($item) => [
                ...$item,
                'infraction_type_label' => AdmissionSlip::INFRACTION_TYPE_LABELS[$item['infraction_type']] ?? ucfirst($item['infraction_type']),
                'offense_unit_label' => AdmissionSlip::OFFENSE_UNIT_LABELS[$item['infraction_type']] ?? '',
            ])->values(),
            'issued'    => $issued->map(fn (AdmissionSlip $slip) => [
                'id'                     => $slip->id,
                'student_name'           => trim("{$slip->student->lastname}, {$slip->student->firstname} {$slip->student->middlename}"),
                'infraction_date'        => $slip->infraction_date->toDateString(),
                'infraction_type'        => $slip->infraction_type,
                'infraction_type_label'  => $slip->infraction_type_label,
                'excused_status'         => $slip->excused_status,
                'unexcused_reason_label' => $slip->unexcused_reason_label,
                'attachment_type_label'  => $slip->attachment_type_label,
                'print_url'              => route('homeroom-attendance.admission-slips.print', $slip),
                'document_url'           => $slip->supporting_document_path
                    ? route('homeroom-attendance.admission-slips.document', $slip)
                    : null,
            ])->values(),
        ]);
    }

    // ── POST /homeroom-attendance/admission-slips ──────────────────────────────

    public function store(Request $request)
    {
        $data = $request->validate([
            'student_id'            => ['required', 'integer'],
            'section_id'            => ['required', 'integer'],
            'infraction_date'       => ['required', 'date'],
            'infraction_type'       => ['required', 'in:absence,tardy,cut_class,cutting_suspected,subject_absence,subject_tardy'],
            'excused_status'        => ['required', 'in:excused,unexcused'],
            'unexcused_reason'      => ['required_if:excused_status,unexcused', 'nullable', 'in:late_filing,no_attachment,personal_reason,others'],
            'unexcused_reason_other' => ['required_if:unexcused_reason,others', 'nullable', 'string', 'max:255'],
            'reason'                => ['nullable', 'string', 'max:255'],
            'offense_count'         => ['nullable', 'integer', 'min:1'],
            'inclusive_start_date'  => ['nullable', 'date'],
            'inclusive_end_date'    => ['nullable', 'date', 'after_or_equal:inclusive_start_date'],
            'attachment_type'       => ['nullable', 'in:medical_certificate,parent_letter'],
            'document_base64'       => ['nullable', 'string'],
        ]);

        if (! empty($data['document_base64'])) {
            $data['supporting_document_path'] = $this->storeDocument($data['document_base64'], $data['student_id']);
        }
        unset($data['document_base64']);

        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $slip = $this->slips->issue($data, Auth::id(), $term->id);

        return redirect()
            ->route('homeroom-attendance.admission-slips.index', ['section' => $data['section_id']])
            ->with('success', 'Class Admission Slip issued.')
            ->with('slip_id', $slip->id);
    }

    // ── GET /homeroom-attendance/admission-slips/{slip}/print ──────────────────

    public function print(AdmissionSlip $slip): StreamedResponse
    {
        $this->assertCanView($slip);

        return $this->pdf->render($slip);
    }

    // ── GET /homeroom-attendance/admission-slips/{slip}/document ────────────────

    /**
     * Streams the document attached to THIS slip only — the S3 key always
     * comes from the slip's own DB column, never from client input, so there
     * is no way to walk this endpoint into an arbitrary S3 path.
     *
     * Content-Type is looked up from our own extension allowlist, never from
     * S3/client-supplied metadata, and the response always forces a download
     * (Content-Disposition: attachment) — otherwise a browser could sniff an
     * uploaded file as HTML/SVG and execute it in this app's origin (stored XSS).
     */
    public function document(AdmissionSlip $slip): StreamedResponse
    {
        $this->assertCanView($slip);

        $s3Key = $slip->supporting_document_path;
        abort_unless($s3Key && Storage::disk('s3')->exists($s3Key), 404);

        $extension = strtolower(pathinfo($s3Key, PATHINFO_EXTENSION));
        $contentType = self::DOCUMENT_TYPES[$extension] ?? 'application/octet-stream';

        $stream = Storage::disk('s3')->readStream($s3Key);

        return new StreamedResponse(function () use ($stream) {
            fpassthru($stream);
        }, 200, [
            'Content-Type'        => $contentType,
            'Content-Disposition' => 'attachment; filename="Admission-Slip-Document-'.$slip->id.'.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Print/document are viewable by whoever may issue slips (Registrar) or
     * has oversight (Administrator/CID Chief via homeroom-attendance.admin),
     * OR by a user named in THIS slip's own notified_user_ids — the
     * homeroom adviser and subject teacher(s) it concerns. That per-record
     * check can't be expressed as route middleware, hence it lives here;
     * see routes/homeroom-attendance.php for the corresponding route change.
     */
    private function assertCanView(AdmissionSlip $slip): void
    {
        $user = Auth::user();
        abort_unless(
            $user->hasAnyPermission(['homeroom-attendance.admission-slip.issue', 'homeroom-attendance.admin'])
                || in_array($user->id, $slip->notified_user_ids ?? [], true),
            403
        );
    }

    private function storeDocument(string $dataUri, int $studentId): string
    {
        return app(AdmissionSlipDocumentStore::class)->store($dataUri, $studentId);
    }
}
