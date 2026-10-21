<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class HazardReportSheet implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
{
    public function __construct(
        private string $title,
        private $rows,
        private string $dateFrom,
        private string $dateTo,
    ) {}

    public function title(): string
    {
        return $this->title;
    }

    public function headings(): array
    {
        return [
            ['Hazard Report — '.$this->title.' Personnel ('.$this->dateFrom.' to '.$this->dateTo.')'],
            [
                '#',
                'Name',
                'Position',
                'Risk Level',
                'Working Days',
                'Actual Exposure (Low)',
                'Actual Exposure (High)',
                'Rate',
                'Remarks',
                'Reclassification Pending',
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
            $row['risk_level'] ? ucfirst($row['risk_level']) : '—',
            $row['working_days'],
            $row['low_days'],
            $row['high_days'],
            $row['rate'] !== null ? round($row['rate'] * 100).'%' : '—',
            $row['remarks'],
            $row['is_reclassification_pending'] ? 'Yes' : '',
        ])->all();
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 12]],
            2 => ['font' => ['bold' => true]],
        ];
    }
}
