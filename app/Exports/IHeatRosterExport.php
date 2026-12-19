<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** iHEAT roster for one cycle. One sheet, grouped by division; status says whether a row is final. */
class IHeatRosterExport implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private array $report) {}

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
