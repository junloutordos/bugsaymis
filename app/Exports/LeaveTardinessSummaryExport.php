<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LeaveTardinessSummaryExport implements FromArray, WithColumnWidths, WithEvents, WithStyles
{
    private const HEADER_ROW = 3;

    private const HEADINGS = [
        'Employee', 'Category', 'Days Late', 'Total Minutes', 'CSC Day Equiv.',
        'VL Charged', 'SL Charged', 'Without Pay (days)', 'Salary Deduction', 'Status', 'Ledger Ref.',
    ];

    private int $rowCount;

    public function __construct(
        private Collection $rows,
        private string $monthLabel,
        private string $generatedBy,
    ) {
        $this->rowCount = $this->rows->count();
    }

    public function array(): array
    {
        $sheet = [
            ['Lates & Undertime Deduction Summary'],
            [$this->monthLabel.' · Generated '.now()->format('F j, Y g:i A').' by '.$this->generatedBy],
            self::HEADINGS,
        ];

        foreach ($this->rows as $r) {
            $sheet[] = [
                $r['user']->name,
                $r['user']->emp_category,
                $r['days_late'],
                $r['total_minutes'],
                $r['day_equivalent'],
                $r['charged_vl'],
                $r['charged_sl'],
                $r['lwop_days'],
                $r['salary_deduction_amount'],
                ucfirst($r['status']),
                $r['ledger_reference'] ?? '—',
            ];
        }

        $sheet[] = [
            'Total: '.$this->rowCount.' employee'.($this->rowCount === 1 ? '' : 's'),
            null, null, null, null, null, null, null,
            round($this->rows->sum('salary_deduction_amount'), 2),
        ];

        return $sheet;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 24, 'B' => 20, 'C' => 10, 'D' => 14, 'E' => 14,
            'F' => 12, 'G' => 12, 'H' => 16, 'I' => 16, 'J' => 10, 'K' => 14,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '1E293B']]],
            2 => ['font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => '64748B']]],
            self::HEADER_ROW => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4F46E5']],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastCol = 'K';
                $lastDataRow = self::HEADER_ROW + $this->rowCount;
                $totalRow = $lastDataRow + 1;

                $sheet->mergeCells("A1:{$lastCol}1");
                $sheet->mergeCells("A2:{$lastCol}2");
                $sheet->getRowDimension(1)->setRowHeight(22);

                $sheet->setAutoFilter('A'.self::HEADER_ROW.":{$lastCol}{$lastDataRow}");
                $sheet->freezePane('A'.(self::HEADER_ROW + 1));

                $sheet->getStyle('A'.self::HEADER_ROW.":{$lastCol}{$lastDataRow}")
                    ->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)
                    ->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFE2E8F0'));

                $sheet->getStyle("A{$totalRow}")->getFont()->setBold(true);
            },
        ];
    }
}
