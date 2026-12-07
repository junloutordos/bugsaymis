<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SignatureActivityAboutSheet extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithStyles, WithTitle
{
    public function __construct(private string $name, private array $summary, private array $filters, private string $generatedBy) {}

    public function bindValue(Cell $cell, mixed $value): bool
    {
        $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

        return true;
    }

    public function array(): array
    {
        return array_merge([
            ['Signature activity report', ''],
            ['Employee', $this->name],
            ['Prepared', $this->generatedBy],
            ['Filters', $this->filters ? implode('; ', $this->filters) : 'None — all activity'],
            ['', ''],
        ], array_map(fn ($k, $v) => [$k, $v], array_keys($this->summary), array_values($this->summary)), [
            ['', ''],
            ['Verify a signature', 'Open its verification link on the Signature activity sheet, or scan the QR code printed on the signed document.'],
        ]);
    }

    public function title(): string
    {
        return 'About this report';
    }

    public function columnWidths(): array
    {
        return ['A' => 26, 'B' => 90];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('A:B')->getAlignment()->setWrapText(true)->setVertical('top');

        return [
            1 => ['font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '0A2A5E']]],
            'A2:A20' => ['font' => ['bold' => true, 'color' => ['rgb' => '334155']]],
        ];
    }
}
