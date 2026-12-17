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
use App\Services\HomeroomAttendance\StudentAdmissionSlipView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\Rule;

/** AtlasGo (student) — see which attendance items need a Class Admission Slip, request one, track it. */
class AdmissionSlipApiController extends Controller
{
    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipRequestService $requests,
        private AdmissionSlipPdfService $pdf,
        private StudentAdmissionSlipView $view,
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
        return response()->json($this->view->overview($this->studentId($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $studentId = $this->studentId($request);
        $data = $request->validate([
            'item_keys' => ['required', 'array', 'min:1', 'max:20'],
            'item_keys.*' => ['string', 'max:64'],
            'reason' => ['required', 'string', 'max:255'],
            'attachment_type' => ['nullable', Rule::in(AdmissionSlip::ATTACHMENT_TYPES)],
            'document_base64' => ['nullable', 'string', 'max:12000000'],
        ]);

        $req = $this->requests->submit(
            $studentId, $data['item_keys'], $data['reason'],
            $data['attachment_type'] ?? null, $data['document_base64'] ?? null,
        );

        return response()->json($this->view->presentRequest($req), 201);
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
}
