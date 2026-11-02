<?php

namespace App\Exports;

use App\Models\Payroll\PayrollVarianceRun;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PayrollVarianceExport implements FromArray, ShouldAutoSize, WithStyles
{
    private const KIND = ['real' => 'Real difference', 'rounding' => 'Rounding', 'missing_in_mis' => 'Only in Excel', 'missing_in_excel' => 'Only in MIS'];

    public function __construct(private PayrollVarianceRun $run)
    {
    }

    public function array(): array
    {
        $s = $this->run->summary;
        $sheet = [
            ['MIS vs Excel payroll comparison'],
            ["Payroll {$this->run->period->payroll_no} · sheet {$this->run->sheet_name} · file {$this->run->filename}"],
            ['Net pay — Excel '.number_format($s['totals']['excel']['net'], 2).' · MIS '.number_format($s['totals']['mis']['net'], 2).' · difference '.number_format($s['totals']['diff']['net'], 2)],
            [],
            ['Employee', 'Kind', 'Item', 'Excel', 'MIS', 'Difference'],
        ];
        foreach ($this->run->details as $d) {
            $sheet[] = [$d['name'], self::KIND[$d['kind']] ?? $d['kind'], $d['label'] ?? '', $d['excel'], $d['mis'], $d['diff']];
        }

        return $sheet;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true, 'size' => 13]], 5 => ['font' => ['bold' => true]]];
    }
}
