<?php

namespace App\Exports\AMS\Sheets;

use App\Exports\AMS\Concerns\FormatsLikertOptions;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One row per respondent per speaker (HRU-31), across the filtered activity
 * set. $fieldLabels maps a raw column name to its question text, in order.
 */
class MonitorSpeakerRawSheet implements FromArray, WithHeadings, WithStyles, WithTitle
{
    use FormatsLikertOptions;

    public function __construct(private Collection $rows, private array $fieldLabels) {}

    public function title(): string
    {
        return 'Raw Feedback - Speakers';
    }

    public function headings(): array
    {
        return [
            'Activity', 'Speaker', 'Topic', 'Respondent Type', 'Respondent Name', 'Submitted At',
            ...array_values($this->fieldLabels),
            'Effectiveness', 'Suggestions', 'Other Topics Wanted',
        ];
    }

    public function array(): array
    {
        return $this->rows->map(fn ($r) => [
            $r->activity?->title ?? "Activity #{$r->activity_id}",
            $r->speaker?->name ?? "Speaker #{$r->speaker_id}",
            $r->speaker?->topic,
            ucfirst($r->participant_type),
            $r->evaluator_name ?? 'Anonymous',
            $r->created_at?->format('Y-m-d H:i'),
            ...array_map(fn ($field) => $this->formatOption($r->$field), array_keys($this->fieldLabels)),
            $r->effectiveness_reason,
            $r->improvement_suggestions,
            $r->other_topics_wanted,
        ])->values()->all();
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
