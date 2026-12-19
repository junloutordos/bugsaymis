<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** iHEAT roster for one cycle. One sheet, grouped by division; status says whether a row is final. */
class IHeatRosterExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private array $report) {}

    /** Workstation is employee-typed text: store strings as text so a leading "=" can never become a formula. */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return 'iHEAT roster';
    }

    public function headings(): array
    {
        return ['Division', 'Employee', 'Position', 'Workstation', 'A', 'B', 'C', 'D', 'E', 'Index', 'Category', 'Status'];
    }

    public function array(): array
    {
        $rows = [];
        foreach ($this->report['divisions'] as $division) {
            foreach ($division['rows'] as $r) {
                $rows[] = [
                    $division['name'], $r['name'], $r['position'], $r['workstation'], $r['a'], $r['b'], $r['c'], $r['d'], $r['e'],
                    $r['index'] !== null ? (float) $r['index'] : null,
                    $r['category'] ?? 'Pending', ucfirst(str_replace('_', ' ', $r['status'])),
                ];
            }
        }
        $t = $this->report['totals'];
        $rows[] = [];
        $rows[] = ['Totals (approved only)', "Approved: {$t['approved']}", "High Risk: {$t['high']}", "Low Risk: {$t['low']}", "Not yet final: {$t['pending']}"];

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
