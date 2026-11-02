<?php

namespace App\Http\Controllers\Payroll;

use App\Exports\PayrollRemittanceExport;
use App\Http\Controllers\Controller;
use App\Models\Payroll\PayrollPeriod;
use App\Services\Payroll\Workbench\PayrollRemittanceService;
use Carbon\Carbon;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class PayrollReportController extends Controller
{
    public function __construct(private PayrollRemittanceService $remittance)
    {
    }

    public function index()
    {
        return Inertia::render('Payroll/Reports/Index', [
            'periods' => PayrollPeriod::orderByDesc('year')->orderByDesc('month')->get()->map(fn ($p) => [
                'id' => $p->id, 'label' => Carbon::create($p->year, $p->month, 1)->format('F Y'), 'payroll_no' => $p->payroll_no, 'status' => $p->status,
            ]),
            'agencies' => collect(PayrollRemittanceService::AGENCIES)->map(fn ($a, $code) => ['code' => $code, 'label' => $a['label']])->values(),
        ]);
    }

    public function remittance(PayrollPeriod $period, string $agency)
    {
        abort_unless(isset(PayrollRemittanceService::AGENCIES[$agency]), 404);

        return Excel::download(new PayrollRemittanceExport($this->remittance->schedule($period, $agency), $period), "remittance-{$agency}-{$period->payroll_no}.xlsx");
    }
}
