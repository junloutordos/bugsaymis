<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Hazard Report as a workbook (Non-Teaching + Teaching sheets), same rows and
 * columns as the on-screen table / PDF so the Hazard Committee can annotate
 * discrepancies cell by cell, plus a Daily Breakdown sheet showing the
 * working behind every Actual Exposure figure.
 */
class HazardReportExport implements WithMultipleSheets
{
    public function __construct(private array $sections, private string $dateFrom, private string $dateTo) {}

    public function sheets(): array
    {
        return [
            new HazardReportSheet('Non-Teaching', $this->sections['non_teaching'], $this->dateFrom, $this->dateTo),
            new HazardReportSheet('Teaching', $this->sections['teaching'], $this->dateFrom, $this->dateTo),
            new HazardReportDailySheet($this->sections),
        ];
    }
}
