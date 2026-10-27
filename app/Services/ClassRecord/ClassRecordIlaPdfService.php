<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordIlaRecord;
use App\Models\ClassRecord\ClassRecordQuarter;

/**
 * Assembles the print data for the Independent Learning Activity Summary
 * PDF — the same date-by-student compliance matrix as IlaGrid.vue, chunked
 * into page-width-safe column blocks for mPDF.
 */
class ClassRecordIlaPdfService
{
    public const DEFAULT_TITLE = 'Independent Learning Activity';

    public const QUARTER_LABELS = ['', 'First', 'Second', 'Third', 'Fourth'];

    /**
     * Max ILA date columns per printed table block. mPDF lays out <th
     * width="%"> columns evenly across the usable page width regardless of
     * count, so this caps how thin each column (and its C/NC mark) gets.
     * Each block beyond the first also forces its own page (see
     * .ila-block-break in ila-pdf-styles.blade.php), so this constant
     * doubles as the page-break boundary for the date matrix.
     */
    private const MAX_DATES_PER_CHUNK = 20;

    public function buildPrintData(ClassRecordQuarter $quarter): array
    {
        $dates = ClassRecordIlaDate::with('assessment:id,title')
            ->where('class_record_quarter_id', $quarter->id)
            ->orderBy('date')
            ->get(['id', 'date', 'title', 'class_record_assessment_id']);

        // Already scoped to is_active + in the viewer's A–Z / Male-Female order, see
        // ClassRecordQuarter::students().
        $students = $quarter->students;

        $recordsMap = ClassRecordIlaRecord::whereHas(
            'ilaDate',
            fn ($q) => $q->where('class_record_quarter_id', $quarter->id)
        )
            ->get(['class_record_ila_date_id', 'class_record_student_id', 'status'])
            ->mapWithKeys(fn ($r) => [
                "{$r->class_record_student_id}_{$r->class_record_ila_date_id}" => $r->status,
            ]);

        $totals = $students->mapWithKeys(function ($student) use ($dates, $recordsMap) {
            $compliant = 0;
            $nonCompliant = 0;
            foreach ($dates as $date) {
                $status = $recordsMap->get("{$student->id}_{$date->id}");
                if ($status === 'compliant') {
                    $compliant++;
                } elseif ($status === 'non_compliant') {
                    $nonCompliant++;
                }
            }

            return [$student->id => ['compliant' => $compliant, 'non_compliant' => $nonCompliant]];
        });

        $chunks = $dates->chunk(self::MAX_DATES_PER_CHUNK)->values();

        return [
            'dates' => $dates,
            'students' => $students,
            'recordsMap' => $recordsMap,
            'totals' => $totals,
            'chunks' => $chunks,
            'activities' => $dates->map(fn ($d) => [
                'date' => $d->date,
                // Graded dates take the real assessment title (same precedence
                // as the WAT print's Assessment column).
                'title' => $d->assessment?->title ?: ($d->title ?: self::DEFAULT_TITLE),
            ])->values(),
        ];
    }
}
