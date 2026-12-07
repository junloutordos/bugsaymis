<?php

namespace App\Exports;

use App\Services\Signature\SignatureActivityService;
use Maatwebsite\Excel\Concerns\FromIterator;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SignatureActivitySheet extends DefaultValueBinder implements FromIterator, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private iterable $rows) {}

    /** Document titles come from users and modules: text only, so a leading "=" can never run as a formula. */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

        return true;
    }

    public function headings(): array
    {
        return SignatureActivityService::EXPORT_HEADINGS;
    }

    public function iterator(): \Iterator
    {
        yield from $this->rows;
    }

    public function title(): string
    {
        return 'Signature activity';
    }

    public function columnWidths(): array
    {
        return ['A' => 20, 'B' => 52, 'C' => 24, 'D' => 14, 'E' => 18, 'F' => 18, 'G' => 16, 'H' => 48, 'I' => 40];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:I1');
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getStyle('A1:I1')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A:I')->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0A2A5E']]],
        ];
    }
}
