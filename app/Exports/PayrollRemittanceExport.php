<?php

namespace App\Exports;

use App\Models\Payroll\PayrollPeriod;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PayrollRemittanceExport implements FromArray, ShouldAutoSize, WithStyles
{
    public function __construct(private array $schedule, private PayrollPeriod $period)
    {
    }

    public function array(): array
    {
        $month = Carbon::create($this->period->year, $this->period->month, 1)->format('F Y');
        $labels = collect($this->schedule['rows'])->flatMap(fn ($r) => array_keys($r['components']))->unique()->values()->all();
        $idLabel = collect($this->schedule['rows'])->flatMap(fn ($r) => array_keys($r['ids']))->first();

        $sheet = [
            [$this->schedule['label'].' remittance schedule'],
            ["Payroll {$this->period->payroll_no} · {$month}"],
            array_merge(['No.', 'Employee'], $idLabel ? [$idLabel] : [], $labels, ['Total']),
        ];
        foreach ($this->schedule['rows'] as $i => $r) {
            $sheet[] = array_merge([$i + 1, $r['name']], $idLabel ? [$r['ids'][$idLabel] ?? ''] : [],
                array_map(fn ($l) => $r['components'][$l] ?? 0, $labels), [$r['total']]);
        }
        $sheet[] = array_merge(['', 'TOTAL'], $idLabel ? [''] : [],
            array_map(fn ($l) => round(collect($this->schedule['rows'])->sum(fn ($r) => $r['components'][$l] ?? 0), 2), $labels), [$this->schedule['total']]);

        return $sheet;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true, 'size' => 13]], 3 => ['font' => ['bold' => true]]];
    }
}
