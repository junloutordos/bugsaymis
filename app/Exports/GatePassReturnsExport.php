<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** One row per unreturned pass. */
class GatePassReturnsExport implements FromArray, ShouldAutoSize, WithHeadings, WithStyles
{
    public function __construct(private iterable $employees) {}

    public function headings(): array
    {
        return ['Employee', 'Category', 'Division', 'Control No.', 'Pass date', 'Type', 'Destination', 'Working days', 'Past grace', 'Last reminded'];
    }

    public function array(): array
    {
        $rows = [];
        foreach ($this->employees as $e) {
            foreach ($e['passes'] as $p) {
                $rows[] = [
                    self::text($e['name']), $e['category'], self::text($e['division']), $p['controlno'], $p['date'],
                    $p['type'], self::text($p['destination']), $p['working_days'], $p['overdue'] ? 'Yes' : 'No', $e['last_reminded'],
                ];
            }
        }

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }

    /** Typed text must never open as a spreadsheet formula. */
    private static function text(?string $value): ?string
    {
        return $value !== null && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
