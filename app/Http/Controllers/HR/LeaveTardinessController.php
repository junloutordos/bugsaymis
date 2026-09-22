<?php

namespace App\Http\Controllers\HR;

use App\Exports\LeaveTardinessSummaryExport;
use App\Http\Controllers\Controller;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveTardinessDeductionLine;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class LeaveTardinessController extends Controller
{
    private const MONTH_RULE = ['regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

    public function __construct(private LeaveTardinessService $tardiness) {}

    /** GET /hr/leave-credits/tardiness?month=YYYY-MM */
    public function index(Request $request)
    {
        $this->authorize('hr.leave.credits.manage');

        $data  = $request->validate(['month' => array_merge(['nullable'], self::MONTH_RULE)]);
        $month = $data['month'] ?? $this->tardiness->defaultMonth()->format('Y-m');
        [$year, $m] = array_map('intval', explode('-', $month));

        return Inertia::render('HR/Leave/Credits/Tardiness', $this->tardiness->workbench($year, $m) + [
            'month'      => $month,
            'firstMonth' => $this->tardiness->firstMonth()->format('Y-m'),
            'divisor'    => (int) config('leave_tardiness.daily_rate_divisor'),
        ]);
    }

    /** POST — build or refresh drafts for every eligible employee. */
    public function prepare(Request $request)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate(['month' => array_merge(['required'], self::MONTH_RULE)]);
        [$year, $m] = array_map('intval', explode('-', $data['month']));

        try {
            $count = $this->tardiness->prepare($year, $m)->count();
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Prepared drafts for {$count} employee(s).");
    }

    /** PATCH — exclude a day (with reason) and/or change what it is charged to. */
    public function updateLine(Request $request, LeaveTardinessDeductionLine $line)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate([
            'is_excluded'      => ['sometimes', 'boolean'],
            'exclusion_reason' => ['nullable', 'string', 'max:255'],
            'charge_to'        => ['sometimes', 'in:VL,SL'],
        ]);

        try {
            if (array_key_exists('is_excluded', $data)) {
                $this->tardiness->excludeLine($line, (bool) $data['is_excluded'], $data['exclusion_reason'] ?? null);
            }
            if (isset($data['charge_to'])) {
                $this->tardiness->chargeLineTo($line->fresh(), $data['charge_to']);
            }
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    /** POST — HR types the monthly salary when no source has one. */
    public function setSalary(Request $request, LeaveTardinessDeduction $deduction)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate(['monthly_salary' => ['required', 'numeric', 'min:1', 'max:9999999.99']]);

        try {
            $this->tardiness->setManualSalary($deduction, (float) $data['monthly_salary']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    /** POST — post one or many drafts; each is attempted independently. */
    public function post(Request $request)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate([
            'ids'      => ['required', 'array', 'min:1'],
            'ids.*'    => ['integer', 'exists:leave_tardiness_deductions,id'],
            'override' => ['sometimes', 'boolean'],
        ]);

        $posted = 0;
        $failed = [];

        foreach (LeaveTardinessDeduction::with('user')->whereIn('id', $data['ids'])->get() as $deduction) {
            try {
                $this->tardiness->post($deduction, Auth::id(), (bool) ($data['override'] ?? false));
                $posted++;
            } catch (RuntimeException $e) {
                $failed[] = $e->getMessage();
            }
        }

        $response = back();
        if ($posted > 0) {
            $response->with('success', "Posted {$posted} deduction(s).");
        }
        if ($failed) {
            $response->with('error', implode(' | ', $failed));
        }

        return $response;
    }

    /** POST — void a posted deduction; the next draft revision opens automatically. */
    public function void(Request $request, LeaveTardinessDeduction $deduction)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $this->tardiness->void($deduction, Auth::id(), $data['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Deduction voided — a new draft is ready for re-processing.');
    }

    /** GET — download the month's summary as a PDF or an Excel workbook (HR reference only). */
    public function export(Request $request)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate([
            'month'  => array_merge(['required'], self::MONTH_RULE),
            'format' => ['required', 'in:pdf,xlsx'],
        ]);
        [$year, $month] = array_map('intval', explode('-', $data['month']));
        $monthLabel = \Carbon\Carbon::create($year, $month, 1)->format('F Y');

        $rows = $this->tardiness->summaryRows($year, $month);

        if ($data['format'] === 'xlsx') {
            return Excel::download(
                new LeaveTardinessSummaryExport($rows, $monthLabel, Auth::user()->name),
                "lates-undertime-{$data['month']}.xlsx"
            );
        }

        return app(\App\Services\HR\LeaveTardinessSummaryPdfService::class)
            ->render($rows, $monthLabel, $data['month']);
    }
}
