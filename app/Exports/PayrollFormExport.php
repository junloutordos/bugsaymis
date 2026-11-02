<?php

namespace App\Exports;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Services\Payroll\Workbench\PayrollAmountInWords;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Excel mirror of the accountant's payroll sheet (values, not formulas). */
class PayrollFormExport implements FromArray, ShouldAutoSize, WithStyles
{
    public function __construct(private PayrollPeriod $period)
    {
    }

    public function array(): array
    {
        $p = $this->period;
        $components = PayrollComponent::active()->get();
        $earn = $components->where('kind', 'earning')->values();
        $ded = $components->where('kind', 'deduction')->values();
        $lines = $p->lines()->with('amounts')->orderBy('serial')->get();
        $from = Carbon::create($p->year, $p->month, 1);
        $amt = fn ($line, $c) => (float) ($line->amounts->firstWhere('component_id', $c->id)->amount ?? 0);

        $sheet = [
            ['PAYROLL'],
            ['For the period '.mb_strtoupper($from->format('F')).' 1-'.$from->copy()->endOfMonth()->day.', '.$p->year],
            ['Entity Name : PHILIPPINE SCIENCE HIGH SCHOOL CARAGA REGION CAMPUS', '', '', 'Payroll No. : '.$p->payroll_no],
            ['Fund Cluster : '.$p->fund_cluster],
            ['We acknowledge receipt of cash shown opposite our name as full compensation for services rendered for the period covered.'],
            array_merge(['Serial No.', 'Name', 'Position'], $earn->pluck('label')->all(), ['Gross Amount Earned'], $ded->pluck('label')->all(), ['Total Deductions', 'Net Amount Due', '1-15', '16-31']),
        ];

        foreach (['STAFF', 'FACULTY'] as $section) {
            $rows = $lines->where('section', $section);
            if ($rows->isEmpty()) {
                continue;
            }
            $sheet[] = [$section];
            foreach ($rows as $l) {
                $sheet[] = array_merge([$l->serial, mb_strtoupper($l->name), $l->position],
                    $earn->map(fn ($c) => $amt($l, $c))->all(), [(float) $l->gross],
                    $ded->map(fn ($c) => $amt($l, $c))->all(), [(float) $l->total_deductions, (float) $l->net, (float) $l->first_half, (float) $l->second_half]);
            }
        }

        $sheet[] = array_merge(['', 'GRAND TOTAL', ''],
            $earn->map(fn ($c) => round($lines->sum(fn ($l) => $amt($l, $c)), 2))->all(), [round((float) $lines->sum('gross'), 2)],
            $ded->map(fn ($c) => round($lines->sum(fn ($l) => $amt($l, $c)), 2))->all(),
            [round((float) $lines->sum('total_deductions'), 2), round((float) $lines->sum('net'), 2), round((float) $lines->sum('first_half'), 2), round((float) $lines->sum('second_half'), 2)]);

        $net = (float) $lines->sum('net');
        $sheet[] = [];
        $sheet[] = ['A  CERTIFIED: Services duly rendered as stated.', '', '', 'C  APPROVED FOR PAYMENT:'];
        $sheet[] = ['B  CERTIFIED: Supporting documents complete and proper; and cash available in the amount of P '.number_format($net, 2)];
        $sheet[] = [PayrollAmountInWords::pesos($net)];
        $sheet[] = ['D  CERTIFIED: Each employee whose name appears on the payroll has been paid the amount as indicated opposite his/her name.'];
        $sheet[] = ['E  ORS/BURS No. : '.($p->ors_burs_no ?? ''), '', '', 'JEV No. : '.($p->jev_no ?? '')];
        $sheet[] = ['Note: PERA and LAWOP computation shall be based on previous month\'s attendance.'];

        return $sheet;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true, 'size' => 14]], 6 => ['font' => ['bold' => true]]];
    }
}
