<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdmissionSlipRequestController extends Controller
{
    public function __construct(private AdmissionSlipRequestService $requests)
    {
    }

    public function approve(Request $request, AdmissionSlipRequest $slipRequest)
    {
        $data = $request->validate([
            'excused_status' => ['required', 'in:excused,unexcused'],
            'unexcused_reason' => ['required_if:excused_status,unexcused', 'nullable', 'in:late_filing,no_attachment,personal_reason,others'],
            'unexcused_reason_other' => ['required_if:unexcused_reason,others', 'nullable', 'string', 'max:255'],
            'offense_count' => ['nullable', 'integer', 'min:1'],
            'attachment_type' => ['nullable', 'in:medical_certificate,parent_letter'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->requests->approve(
                $slipRequest, Auth::id(), $data['excused_status'],
                $data['offense_count'] ?? null, $data['attachment_type'] ?? null, $data['note'] ?? null,
                $data['unexcused_reason'] ?? null, $data['unexcused_reason_other'] ?? null,
            );
        } catch (HttpException $e) {
            return $this->flashBusinessError($e);
        }

        return back()->with('success', 'Request approved — Class Admission Slip issued.');
    }

    public function reject(Request $request, AdmissionSlipRequest $slipRequest)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        try {
            $this->requests->reject($slipRequest, Auth::id(), $data['note']);
        } catch (HttpException $e) {
            return $this->flashBusinessError($e);
        }

        return back()->with('success', 'Request rejected.');
    }

    /** Business-rule 422s (already reviewed, items resolved…) surface as a flash message, not Inertia's raw error page. */
    private function flashBusinessError(HttpException $e)
    {
        if ($e->getStatusCode() !== 422) {
            throw $e;
        }

        return back()->with('error', $e->getMessage());
    }

    /** Streams THIS request's own document only — key from the DB column, type from our allowlist, always a download. */
    public function document(AdmissionSlipRequest $slipRequest): StreamedResponse
    {
        $key = $slipRequest->supporting_document_path;
        abort_unless($key && Storage::disk('s3')->exists($key), 404);

        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $stream = Storage::disk('s3')->readStream($key);

        return new StreamedResponse(fn () => fpassthru($stream), 200, [
            'Content-Type' => AdmissionSlipDocumentStore::TYPES[$ext] ?? 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="Slip-Request-'.$slipRequest->id.'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
