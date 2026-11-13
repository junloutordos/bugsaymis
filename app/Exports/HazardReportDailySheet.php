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

/**
 * One line per employee per DTR day — the working behind each Actual Exposure
 * figure, so the Hazard Committee can check any day's credit.
 */
class HazardReportDailySheet implements FromArray, WithColumnWidths, WithEvents, WithHeadings, WithTitle
{
    private int $count = 0;

    public function __construct(private array $sections) {}

    public function title(): string
    {
        return 'Daily Breakdown';
    }

    public function headings(): array
    {
        return [[
            'Name', 'Category', 'Date', 'Day', 'Status', 'Official Time', 'Time In', 'Time Out',
            'Gate Pass (actual out – in)', 'Hours in Campus', 'Credit',
        ]];
    }

    public function array(): array
    {
        $out = [];
        foreach (['non_teaching' => 'Non-Teaching', 'teaching' => 'Teaching'] as $key => $label) {
            foreach ($this->sections[$key] as $row) {
                foreach ($row['daily'] ?? [] as $day) {
                    $date  = Carbon::parse($day['date']);
                    $out[] = [
                        $row['name'],
                        $label,
                        $date->format('M j, Y'),
                        $date->format('D'),
                        $day['status'].($day['pending_penned'] ? ' (penned entry pending review)' : ''),
                        $day['official_time'],
                        $day['time_in'],
                        $day['time_out'],
                        implode("\n", $day['gatepasses']),
                        round($day['minutes'] / 60, 2),
                        $day['credit'],
                    ];
                }
            }
        }
        $this->count = count($out);

        return $out;
    }

    public function columnWidths(): array
    {
        return ['A' => 32, 'B' => 14, 'C' => 14, 'D' => 7, 'E' => 34, 'F' => 22, 'G' => 11, 'H' => 11, 'I' => 26, 'J' => 12, 'K' => 9];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet   = $event->sheet->getDelegate();
                $lastRow = 1 + $this->count;

                $sheet->getStyle('A1:K1')->applyFromArray([
                    'font'      => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F1F4B']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(28);
                $sheet->getStyle("A1:K{$lastRow}")->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
                ]);
                $sheet->getStyle("I1:I{$lastRow}")->getAlignment()->setWrapText(true);
                $sheet->getStyle("J2:K{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("J2:J{$lastRow}")->getNumberFormat()->setFormatCode('0.00');
                $sheet->freezePane('B2');
                $sheet->setAutoFilter("A1:K{$lastRow}");
            },
        ];
    }
}
