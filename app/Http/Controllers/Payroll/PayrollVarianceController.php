<?php

namespace App\Http\Controllers\Payroll;

use App\Exports\PayrollVarianceExport;
use App\Http\Controllers\Controller;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollVarianceRun;
use App\Services\AuditLogger;
use App\Services\Payroll\Workbench\PayrollSheetParser;
use App\Services\Payroll\Workbench\PayrollVarianceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class PayrollVarianceController extends Controller
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(private PayrollSheetParser $parser, private PayrollVarianceService $variance)
    {
    }

    public function index()
    {
        $label = fn ($p) => Carbon::create($p->year, $p->month, 1)->format('F Y');

        return Inertia::render('Payroll/Variance/Index', [
            'periods' => PayrollPeriod::orderByDesc('year')->orderByDesc('month')->get()->map(fn ($p) => ['id' => $p->id, 'label' => $label($p), 'payroll_no' => $p->payroll_no, 'status' => $p->status, 'source' => $p->source])->values(),
            'runs' => PayrollVarianceRun::with(['period', 'creator:id,name'])->latest('id')->limit(20)->get()->map(fn ($r) => [
                'id' => $r->id, 'period' => $label($r->period), 'filename' => $r->filename, 'sheet' => $r->sheet_name, 'summary' => $r->summary,
                'by' => $r->creator?->name, 'at' => $r->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /** JSON body { file_base64, filename, sheet? } — never multipart (Cloudflare WAF). */
    public function compare(Request $request, PayrollPeriod $period): JsonResponse
    {
        $data = $request->validate(['file_base64' => 'required|string|max:14500000', 'filename' => 'nullable|string|max:150', 'sheet' => 'nullable|string|max:100']);

        $bytes = base64_decode(preg_replace('/^data:[^;]*;base64,/', '', $data['file_base64']), true);
        if ($bytes === false || $bytes === '') {
            return $this->fail('The file could not be read.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            return $this->fail('The file is larger than 10 MB.');
        }
        if (! str_starts_with($bytes, "PK\x03\x04")) {
            return $this->fail('Please upload an Excel (.xlsx) workbook.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'payroll-var-').'.xlsx';
        file_put_contents($tmp, $bytes);
        try {
            $sheets = $this->parser->sheetNames($tmp);
            $sheet = $data['sheet'] ?? collect($sheets)->filter(fn ($s) => $this->parser->monthOf($s) === $period->month)->last();
            if (! $sheet || ! in_array($sheet, $sheets, true)) {
                return response()->json(['choose_sheet' => true, 'sheets' => $sheets]);
            }

            try {
                $parsed = $this->parser->parse($tmp, $sheet);
            } catch (\InvalidArgumentException $e) {
                return $this->fail($e->getMessage());
            }
            if ($parsed['rows'] === []) {
                return $this->fail("Sheet '{$sheet}' has no employee rows — check that it is the right month's payroll sheet.");
            }
        } catch (\Throwable $e) {
            return $this->fail('That file could not be opened as a payroll workbook.');
        } finally {
            @unlink($tmp);
        }

        $key = sprintf('payroll/variance/%s-%s.xlsx', preg_replace('/[^A-Za-z0-9_-]/', '', $period->payroll_no), now()->format('YmdHis'));
        Storage::disk('s3')->put($key, $bytes);

        $result = $this->variance->compare($period, $parsed);
        $run = $this->variance->record($period, $result, $data['filename'] ?? 'workbook.xlsx', $sheet, $key, $request->user()->id);
        AuditLogger::log(['action' => 'payroll_variance_run', 'auditable_type' => PayrollPeriod::class, 'auditable_id' => $period->id,
            'new_values' => ['run' => $run->id, 'real' => $result['summary']['real'], 'rounding' => $result['summary']['rounding']]]);

        return response()->json(['run_id' => $run->id, 'summary' => $result['summary']]);
    }

    public function show(PayrollVarianceRun $run): JsonResponse
    {
        return response()->json(['run' => [
            'id' => $run->id, 'filename' => $run->filename, 'sheet_name' => $run->sheet_name, 'period_id' => $run->period_id,
            'created_at' => $run->created_at?->toIso8601String(), 'summary' => $run->summary, 'details' => $run->details,
        ]]);
    }

    public function export(PayrollVarianceRun $run)
    {
        return Excel::download(new PayrollVarianceExport($run->load('period')), 'variance-'.$run->period->payroll_no.'-run'.$run->id.'.xlsx');
    }

    private function fail(string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => ['file_base64' => [$message]]], 422);
    }
}
