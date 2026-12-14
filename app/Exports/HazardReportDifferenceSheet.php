<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Actual report only: who differs from the endorsed advance computation. */
class HazardReportDifferenceSheet implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
{
    public function __construct(private array $differences) {}

    public function title(): string
    {
        return 'Changes from Advance';
    }

    public function headings(): array
    {
        return ['Name', 'Advance Days', 'Actual Days', 'Advance Rate', 'Actual Rate'];
    }

    public function array(): array
    {
        $rate = fn (?float $r) => $r === null ? '—' : round($r * 100).'%';

        return array_map(fn (array $d) => [
            $d['name'], $d['advance_days'] ?? '—', $d['actual_days'] ?? '—', $rate($d['advance_rate']), $rate($d['actual_rate']),
        ], $this->differences);
    }
}
