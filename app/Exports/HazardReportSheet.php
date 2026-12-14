<?php

namespace App\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class HazardReportSheet implements FromArray, WithColumnWidths, WithEvents, WithHeadings, WithTitle
{
    private const HEADER_ROW = 4;

    public function __construct(
        private string $title,
        private $rows,
        private string $dateFrom,
        private string $dateTo,
        private ?string $cutOff = null,
    ) {}

    public function title(): string
    {
        return $this->title;
    }

    public function headings(): array
    {
        return [
            ['List of PSHS-CRC Personnel by Exposure Risk Level and Actual Exposure'],
            [$this->title.' Personnel — '.Carbon::parse($this->dateFrom)->format('F j, Y').' to '.Carbon::parse($this->dateTo)->format('F j, Y')
                .($this->cutOff ? ' — Advance Computation, actual DTR up to '.Carbon::parse($this->cutOff)->format('F j, Y') : '')],
            [],
            [
                '#',
                'Name',
                'Position',
                'Risk Level',
                'Working Days',
                'Days not in Campus',
                'Actual Exposure (Low)',
                'Actual Exposure (High)',
                'Rate',
                'Remarks',
                'Reclassification Pending',
                ...($this->cutOff ? ['Actual Days', 'Projected Days'] : []),
            ],
        ];
    }

    public function array(): array
    {
        $n = 0;

        return collect($this->rows)->map(fn ($row) => [
            ++$n,
            $row['name'],
            $row['position'],
            ['low' => 'Low', 'high' => 'High', 'for_certification' => 'For Certification'][$row['risk_level']] ?? 'Not Certified',
            $row['working_days'],
            $row['days_not_in_campus'],
            $row['low_days'],
            $row['high_days'],
            $row['rate'],
            $row['remarks'],
            $row['is_reclassification_pending'] ? 'Yes' : '',
            ...($this->cutOff ? [
                (float) ($row['low_days'] ?? $row['high_days'] ?? 0) - (float) ($row['projected_days'] ?? 0),
                (float) ($row['projected_days'] ?? 0),
            ] : []),
        ])->all();
    }

    public function columnWidths(): array
    {
        return ['A' => 5, 'B' => 32, 'C' => 30, 'D' => 16, 'E' => 10, 'F' => 12, 'G' => 12, 'H' => 12, 'I' => 8, 'J' => 80, 'K' => 16];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet   = $event->sheet->getDelegate();
                $header  = self::HEADER_ROW;
                $lastRow = max($header, $header + count($this->rows));

                if ($this->cutOff) {
                    $sheet->getStyle("L{$header}:M{$header}")->getFont()->setBold(true);
                    $sheet->getColumnDimension('L')->setWidth(12);
                    $sheet->getColumnDimension('M')->setWidth(14);
                }

                $sheet->mergeCells('A1:K1');
                $sheet->mergeCells('A2:K2');
                $sheet->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '0F1F4B']]]);
                $sheet->getStyle('A2')->applyFromArray(['font' => ['size' => 10, 'color' => ['rgb' => '475569']]]);

                $sheet->getStyle("A{$header}:K{$header}")->applyFromArray([
                    'font'      => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F1F4B']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                ]);
                $sheet->getRowDimension($header)->setRowHeight(32);

                $sheet->getStyle("A{$header}:K{$lastRow}")->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
                ]);

                if ($lastRow > $header) {
                    $sheet->getStyle('A'.($header + 1).":K{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
                    $sheet->getStyle('J'.($header + 1).":J{$lastRow}")->getAlignment()->setWrapText(true);
                    foreach (['A', 'E', 'F', 'G', 'H', 'I', 'K'] as $col) {
                        $sheet->getStyle($col.($header + 1).":{$col}{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }
                    $sheet->getStyle('I'.($header + 1).":I{$lastRow}")->getNumberFormat()->setFormatCode('0%');
                    $sheet->getStyle('I'.($header + 1).":I{$lastRow}")->getFont()->setBold(true);
                }

                $sheet->freezePane('C'.($header + 1));
                $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToWidth(1)->setFitToHeight(0);
                $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($header, $header);
            },
        ];
    }
}
