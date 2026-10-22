<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SubjectAttendanceComplianceExport implements FromArray, WithColumnWidths, WithStyles
{
    private array $headerRows = [];

    public function __construct(private array $report)
    {
    }

    public function array(): array
    {
        $r = $this->report;
        $rows = [
            ['Subject Teacher Attendance Compliance'],
            ["School Year {$r['school_year']} · {$r['quarter_label']} · Generated {$r['generated_at']} by {$r['generated_by']}"],
            [],
        ];

        foreach ($r['sections'] as $s) {
            $rows[] = [$s['name'].($s['adviser'] ? ' — Adviser: '.$s['adviser'] : '')];
            $this->headerRows[] = count($rows);
            $rows[] = ['Subject', 'Teacher', 'Meetings', 'Logged', 'Not logged', 'Waived', 'Rate %', 'Dates not logged'];
            $missingDates = [];
            foreach ($s['missing'] as $teacher => $items) {
                foreach ($items as $i) {
                    $missingDates[$teacher.'|'.$i['subject']] = implode(', ', array_map(fn ($d) => date('M j', strtotime($d)), $i['dates']));
                }
            }
            foreach ($s['subjects'] as $sub) {
                $rows[] = [
                    $sub['subject'], $sub['teacher'], $sub['expected'], $sub['logged'], $sub['missing'], $sub['waived'],
                    $sub['rate'], $missingDates[$sub['teacher'].'|'.$sub['subject']] ?? '',
                ];
            }
            $rows[] = ['Section total', '', $s['summary']['expected'], $s['summary']['logged'], $s['summary']['missing'], $s['summary']['waived'] ?? 0, $s['summary']['rate'], ''];
            $rows[] = [];
        }

        return $rows;
    }

    public function columnWidths(): array
    {
        return ['A' => 34, 'B' => 30, 'C' => 11, 'D' => 9, 'E' => 11, 'F' => 9, 'G' => 9, 'H' => 60];
    }

    public function styles(Worksheet $sheet): array
    {
        $styles = [1 => ['font' => ['bold' => true, 'size' => 14]]];
        foreach ($this->headerRows as $row) {
            $styles[$row] = ['font' => ['bold' => true], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'EEF1F6']]];
            $styles[$row - 1] = ['font' => ['bold' => true, 'size' => 12]];
        }

        return $styles;
    }
}
