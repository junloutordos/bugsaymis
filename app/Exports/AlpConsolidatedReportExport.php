<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/** A consolidated ALP report (SWR-2026-0075) as one sheet. */
class AlpConsolidatedReportExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithTitle
{
    public function __construct(private array $report, private string $schoolYear) {}

    /** Club and person names are admin-entered text: store strings as text so a leading "=" can never become a formula. */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function headings(): array
    {
        return array_column($this->report['columns'], 'label');
    }

    public function array(): array
    {
        $keys = array_column($this->report['columns'], 'key');
        $lines = array_map(fn ($row) => array_map(fn ($key) => $row[$key] ?? '', $keys), $this->report['rows']);
        if ($this->report['totals']) {
            $lines[] = array_map(fn ($key) => $this->report['totals'][$key] ?? '', $keys);
        }

        return $lines;
    }

    public function title(): string
    {
        return mb_substr(preg_replace('/[\\\\\/?*:\[\]]/', '', $this->report['title'].' '.$this->schoolYear), 0, 31);
    }
}
