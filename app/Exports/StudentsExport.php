<?php

namespace App\Exports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StudentsExport implements FromArray, WithColumnWidths, WithEvents, WithStyles
{
    // PhpSpreadsheet's fromArray() silently drops empty row arrays rather than
    // reserving a blank row, so there is no gap between the subtitle and the header.
    private const HEADER_ROW = 3;

    private const HEADINGS = [
        'Last Name', 'First Name', 'Middle Name', 'Sex', 'Student No',
        'LRN', 'Birthdate', 'Email', 'Mobile Number', 'Section',
        'House No.', 'Barangay', 'Municipality/City', 'Province', 'Region', 'Zip Code',
    ];

    private int $rowCount;

    public function __construct(
        private Collection $rows,
        private string $summary,
        private string $generatedBy,
    ) {
        $this->rowCount = $this->rows->count();
    }

    public function array(): array
    {
        $sheet = [
            ["PSHS-CRC Student Master List"],
            [$this->summary . ' · Generated ' . now()->format('F j, Y g:i A') . ' by ' . $this->generatedBy],
            self::HEADINGS,
        ];

        foreach ($this->rows as $s) {
            $sheet[] = [
                $this->sanitizeCell($s->lastname),
                $this->sanitizeCell($s->firstname),
                $this->sanitizeCell($s->middlename),
                $this->sanitizeCell($s->sex),
                $this->sanitizeCell($s->pisaysystemID),
                $this->sanitizeCell($s->lrn),
                $s->birthday ? Carbon::parse($s->birthday)->format('Y-m-d') : null,
                $this->sanitizeCell($s->student_email),
                $this->sanitizeCell($s->studentcontact),
                $this->sanitizeCell($s->current_section_name) ?: '—',
                $this->sanitizeCell($s->houseno),
                $this->sanitizeCell($s->barangay),
                $this->sanitizeCell($s->municipal),
                $this->sanitizeCell($s->province),
                $this->sanitizeCell($s->region),
                $this->sanitizeCell($s->zipcode),
            ];
        }

        $sheet[] = ['Total: ' . $this->rowCount . ' student' . ($this->rowCount === 1 ? '' : 's')];

        return $sheet;
    }

    /**
     * Registrar-entered fields (names, email, contact no., section) are untrusted input.
     * Prefix values starting with =, +, -, @ (or a tab/CR) with a single quote so Excel/
     * Sheets renders them as literal text instead of evaluating them as a formula.
     */
    private function sanitizeCell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 20, 'B' => 18, 'C' => 18, 'D' => 8, 'E' => 14,
            'F' => 16, 'G' => 14, 'H' => 28, 'I' => 16, 'J' => 20,
            'K' => 12, 'L' => 16, 'M' => 20, 'N' => 18, 'O' => 16, 'P' => 10,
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
                $lastCol = 'P';
                $lastDataRow = self::HEADER_ROW + $this->rowCount;
                $totalRow = $lastDataRow + 1;

                $sheet->mergeCells("A1:{$lastCol}1");
                $sheet->mergeCells("A2:{$lastCol}2");
                $sheet->getRowDimension(1)->setRowHeight(22);

                $sheet->setAutoFilter("A" . self::HEADER_ROW . ":{$lastCol}{$lastDataRow}");
                $sheet->freezePane('A' . (self::HEADER_ROW + 1));

                $sheet->getStyle("A" . self::HEADER_ROW . ":{$lastCol}{$lastDataRow}")
                    ->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)
                    ->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFE2E8F0'));

                $sheet->getStyle("A{$totalRow}")->getFont()->setBold(true);
            },
        ];
    }
}
