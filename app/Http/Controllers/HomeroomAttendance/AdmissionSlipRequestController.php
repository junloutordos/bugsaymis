<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipSigningService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\Rule;
use App\Models\HomeroomAttendance\AdmissionSlip;

class AdmissionSlipRequestController extends Controller
{
    public function __construct(
        private AdmissionSlipRequestService $requests,
        private AdmissionSlipSigningService $signing,
    ) {
    }

    public function approve(Request $request, AdmissionSlipRequest $slipRequest)
    {
        $data = $request->validate([
            // The single excused_status is the legacy uniform form: needed only when no per-date `decisions` list is sent.
            // An empty list is valid (every date already covered, nothing to decide); `required_without` treated it as missing (ERR-2026-0202).
            'excused_status' => [\Illuminate\Validation\Rule::requiredIf(fn () => ! is_array($request->input('decisions'))), 'nullable', 'in:excused,unexcused'],
            // Per-date determinations (Excused / Unexcused / Returned). The service refuses an empty list while any date is still open.
            'decisions' => ['nullable', 'array'],
            'decisions.*.key' => ['required_with:decisions', 'string', 'max:100'],
            'decisions.*.action' => ['required_with:decisions', 'in:approve,reject'],
            'decisions.*.excused_status' => ['nullable', 'in:excused,unexcused'],
            'decisions.*.unexcused_reason' => ['nullable', 'in:late_filing,no_attachment,personal_reason,others'],
            'decisions.*.unexcused_reason_other' => ['nullable', 'string', 'max:255'],
            'decisions.*.note' => ['nullable', 'string', 'max:255'],
            'unexcused_reason' => ['required_if:excused_status,unexcused', 'nullable', 'in:late_filing,no_attachment,personal_reason,others'],
            'unexcused_reason_other' => ['required_if:unexcused_reason,others', 'nullable', 'string', 'max:255'],
            'offense_count' => ['nullable', 'integer', 'min:1'],
            'attachment_type' => ['nullable', Rule::in(AdmissionSlip::ATTACHMENT_TYPES)],
            'note' => ['nullable', 'string', 'max:255'],
            'sign_now' => ['nullable', 'boolean'],
            'pin' => ['nullable', 'string', 'max:12'],
        ]);

        // Registrar signs every slip this approval issues; refuse a bad PIN before anything is issued.
        $signNow = (bool) ($data['sign_now'] ?? false);
        if ($signNow) {
            $this->signing->assertCanSignAtIssue(Auth::user(), $data['pin'] ?? null);
        }

        try {
            $this->requests->approve(
                $slipRequest, Auth::id(), $data['excused_status'] ?? 'excused',
                $data['offense_count'] ?? null, $data['attachment_type'] ?? null, $data['note'] ?? null,
                $data['unexcused_reason'] ?? null, $data['unexcused_reason_other'] ?? null,
                $data['decisions'] ?? null,
                $signNow, $data['pin'] ?? null,
            );
        } catch (HttpException $e) {
            return $this->flashBusinessError($e);
        }

        return back()->with('success', $signNow
            ? 'Request approved — Class Admission Slip issued and signed.'
            : 'Request approved — Class Admission Slip issued.');
    }

    public function reject(Request $request, AdmissionSlipRequest $slipRequest)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        try {
            $this->requests->reject($slipRequest, Auth::id(), $data['note']);
        } catch (HttpException $e) {
            return $this->flashBusinessError($e);
        }

        return back()->with('success', 'Request returned to the student.');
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
