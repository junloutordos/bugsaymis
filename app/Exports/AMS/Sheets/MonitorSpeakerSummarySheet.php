<?php

namespace App\Exports\AMS\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One row per speaker across the (already-filtered) activity set. The two
 * averages are on different scales: Topic is 1-3 (Low..Excellent), Resource
 * Person is 1-5 (Strongly Disagree..Strongly Agree).
 */
class MonitorSpeakerSummarySheet implements FromArray, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private array $rows) {}

    public function title(): string
    {
        return 'Speaker Summary';
    }

    public function headings(): array
    {
        return [
            'Activity', 'Type', 'Speaker', 'Designation / Office', 'Topic',
            'Responses', 'Topic/Subject Matter Avg (1-3)', 'Resource Person Avg (1-5)',
        ];
    }

    public function array(): array
    {
        return array_map(fn ($r) => [
            $r['activity'],
            $r['activity_type'] === 'training_workshop_seminar' ? 'Training/Workshop/Seminar' : 'In-house',
            $r['speaker'],
            $r['designation'] ?? '—',
            $r['topic'] ?? '—',
            $r['responses'],
            $r['topic_avg'] ?? '—',
            $r['speaker_avg'] ?? '—',
        ], $this->rows);
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
