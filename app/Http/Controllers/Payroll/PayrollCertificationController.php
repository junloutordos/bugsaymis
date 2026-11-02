<?php

namespace App\Http\Controllers\Payroll;

use App\Exports\PayrollFormExport;
use App\Http\Controllers\Controller;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodEvent;
use App\Services\AuditLogger;
use App\Services\Payroll\Workbench\PayrollCertificationException;
use App\Services\Payroll\Workbench\PayrollCertificationService;
use App\Services\Payroll\Workbench\PayrollFormPdfService;
use App\Services\Payroll\Workbench\PayrollReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class PayrollCertificationController extends Controller
{
    private const SCAN_MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private PayrollCertificationService $cert,
        private PayrollFormPdfService $pdf,
        private PayrollReleaseService $release,
    ) {
    }

    public function submit(Request $request, PayrollPeriod $period)
    {
        try {
            $this->cert->submit($period, $request->user()->id);
        } catch (PayrollCertificationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Submitted for certification. The payroll is now locked.');
    }

    public function sign(Request $request, PayrollPeriod $period): JsonResponse
    {
        $data = $request->validate(['slot' => 'required|string|max:4', 'pin' => 'nullable|string|max:12']);

        try {
            $this->cert->sign($period, $data['slot'], $request->user(), $data['pin'] ?? null);   // a bad PIN throws a ValidationException (422 with errors.pin)
        } catch (PayrollCertificationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => $period->fresh()->status]);
    }

    public function reopen(Request $request, PayrollPeriod $period)
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:255']);

        try {
            $this->cert->reopen($period, $request->user(), $data['reason']);
        } catch (PayrollCertificationException $e) {
            return $request->wantsJson() ? response()->json(['message' => $e->getMessage()], 422) : back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Payroll reopened. All signatures were voided.');
    }

    public function release(Request $request, PayrollPeriod $period)
    {
        try {
            $r = $this->release->release($period, $request->user()->id);
        } catch (PayrollCertificationException $e) {
            return back()->with('error', $e->getMessage());
        }

        $skipped = count($r['loans']['skipped']);

        return back()->with('success', "Payroll released: {$r['items']} payslips ready, {$r['loans']['posted']} loan payment(s) posted".($skipped ? ", {$skipped} loan(s) need review" : '').'.');
    }

    public function formPdf(Request $request, PayrollPeriod $period)
    {
        $mode = (string) $request->query('mode', 'signed');
        abort_unless(in_array($mode, PayrollFormPdfService::MODES, true), 422, 'Print mode must be signed or blank.');

        return response($this->pdf->render($period, $mode), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="payroll-'.$period->payroll_no.($mode === 'blank' ? '-blank' : '').'.pdf"',
        ]);
    }

    public function formXlsx(PayrollPeriod $period)
    {
        return Excel::download(new PayrollFormExport($period), 'payroll-'.$period->payroll_no.'.xlsx');
    }

    /** JSON body { file_base64: data URI or raw base64, filename } — never multipart (Cloudflare WAF). */
    public function scanStore(Request $request, PayrollPeriod $period): JsonResponse
    {
        $data = $request->validate(['file_base64' => 'required|string|max:14500000', 'filename' => 'nullable|string|max:150']);

        $raw = preg_replace('/^data:[^;]*;base64,/', '', $data['file_base64']);
        $bytes = base64_decode($raw, true);
        if ($bytes === false || $bytes === '') {
            return response()->json(['message' => 'The file could not be read.', 'errors' => ['file_base64' => ['The file could not be read.']]], 422);
        }
        if (strlen($bytes) > self::SCAN_MAX_BYTES) {
            return response()->json(['message' => 'The file is larger than 10 MB.', 'errors' => ['file_base64' => ['The file is larger than 10 MB.']]], 422);
        }
        $ext = match (true) {
            str_starts_with($bytes, '%PDF') => 'pdf',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($bytes, "\x89PNG") => 'png',
            default => null,
        };
        if (! $ext) {
            return response()->json(['message' => 'Only PDF, JPEG or PNG files are accepted.', 'errors' => ['file_base64' => ['Only PDF, JPEG or PNG files are accepted.']]], 422);
        }

        $path = sprintf('payroll/scans/%s-%s.%s', preg_replace('/[^A-Za-z0-9_-]/', '', $period->payroll_no), now()->format('YmdHis'), $ext);
        Storage::disk('s3')->put($path, $bytes);
        $period->update(['wet_scan_path' => $path, 'wet_scan_uploaded_at' => now()]);

        PayrollPeriodEvent::create(['period_id' => $period->id, 'event' => 'scan_uploaded', 'by_user_id' => $request->user()->id, 'meta' => ['filename' => $data['filename'] ?? null, 'bytes' => strlen($bytes)]]);
        AuditLogger::log(['action' => 'payroll_scan_uploaded', 'auditable_type' => PayrollPeriod::class, 'auditable_id' => $period->id, 'new_values' => ['filename' => $data['filename'] ?? null, 'bytes' => strlen($bytes)]]);

        return response()->json(['ok' => true, 'uploaded_at' => $period->wet_scan_uploaded_at->toIso8601String()]);
    }

    public function scanShow(PayrollPeriod $period)
    {
        abort_unless($period->wet_scan_path && Storage::disk('s3')->exists($period->wet_scan_path), 404);
        $bytes = Storage::disk('s3')->get($period->wet_scan_path);
        $type = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($period->wet_scan_path, PATHINFO_EXTENSION)] ?? 'application/octet-stream';

        return response($bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => 'inline; filename="'.basename($period->wet_scan_path).'"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
