<?php

namespace App\Http\Controllers\StudentAttendance\Api;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\Student;
use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** AtlasGo (student) — see which attendance items need a Class Admission Slip, request one, track it. */
class AdmissionSlipApiController extends Controller
{
    private const LABELS = [
        'absence' => 'Absence',
        'tardy' => 'Tardy',
        'cut_class' => 'Cut Class',
        'cutting_suspected' => 'Cut Class — for verification',
        'cutting' => 'Cut Class',
        'subject_absence' => 'Absent in subject',
        'subject_tardy' => 'Tardy in subject',
    ];

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipRequestService $requests,
        private AdmissionSlipPdfService $pdf,
    ) {
    }

    /** Parents and students share Sanctum and overlapping ids — only a Student may use these endpoints. */
    private function studentId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof Student, 403);

        return (int) $user->id;
    }

    public function index(Request $request): JsonResponse
    {
        $studentId = $this->studentId($request);
        $needs = $this->slips->pendingForStudent($studentId);

        return response()->json([
            'needs_slip' => $needs->map(fn ($i) => [
                'item_key' => $i['item_key'],
                'date' => $i['date'],
                'infraction_type' => $i['infraction_type'],
                'label' => self::LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                'subjects' => $i['subjects'],
                'request_status' => $i['request_status'],
            ])->values(),
            'requests' => AdmissionSlipRequest::where('student_id', $studentId)->latest()->limit(50)->get()
                ->map(fn ($r) => $this->presentRequest($r))->values(),
            'slips' => AdmissionSlip::where('student_id', $studentId)->latest('issued_at')->limit(50)->get()
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'infraction_date' => $s->infraction_date->toDateString(),
                    'label' => self::LABELS[$s->infraction_type] ?? $s->infraction_type,
                    'excused_status' => $s->excused_status,
                    'issued_at' => $s->issued_at?->toIso8601String(),
                    'has_document' => (bool) $s->supporting_document_path,
                ])->values(),
            'badge' => $needs->whereNull('request_status')->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $studentId = $this->studentId($request);
        $data = $request->validate([
            'item_keys' => ['required', 'array', 'min:1', 'max:20'],
            'item_keys.*' => ['string', 'max:64'],
            'reason' => ['required', 'string', 'max:255'],
            'attachment_type' => ['nullable', 'in:medical_certificate,parent_letter'],
            'document_base64' => ['nullable', 'string', 'max:12000000'],
        ]);

        $req = $this->requests->submit(
            $studentId, $data['item_keys'], $data['reason'],
            $data['attachment_type'] ?? null, $data['document_base64'] ?? null,
        );

        return response()->json($this->presentRequest($req), 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $studentId = $this->studentId($request);
        $this->requests->cancel(AdmissionSlipRequest::findOrFail($id), $studentId);

        return response()->json(['message' => 'Request cancelled.']);
    }

    public function slipPdf(Request $request, AdmissionSlip $slip): StreamedResponse
    {
        abort_unless($slip->student_id === $this->studentId($request), 404);

        return $this->pdf->render($slip);
    }

    public function requestDocument(Request $request, int $id): StreamedResponse
    {
        $req = AdmissionSlipRequest::findOrFail($id);
        abort_unless($req->student_id === $this->studentId($request), 404);

        $key = $req->supporting_document_path;
        abort_unless($key && Storage::disk('s3')->exists($key), 404);

        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $stream = Storage::disk('s3')->readStream($key);

        return new StreamedResponse(fn () => fpassthru($stream), 200, [
            'Content-Type' => AdmissionSlipDocumentStore::TYPES[$ext] ?? 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="request-'.$req->id.'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function presentRequest(AdmissionSlipRequest $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'reason' => $r->reason,
            'attachment_type' => $r->attachment_type,
            'has_document' => (bool) $r->supporting_document_path,
            'decision_note' => $r->decision_note,
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
            'items' => collect($r->items)->map(fn ($i) => [
                'date' => $i['date'],
                'label' => self::LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                'outcome' => $i['outcome'] ?? null,
                'note' => $i['note'] ?? null,
            ])->values(),
            'slip_ids' => $r->admission_slip_ids ?? [],
        ];
    }
}
