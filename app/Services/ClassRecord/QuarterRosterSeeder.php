<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use Illuminate\Support\Facades\DB;

/**
 * Rosters are stored per quarter, so a newly opened Q2–Q4 started empty and
 * the teacher had to rebuild it (electives cannot even auto-populate). This
 * seeds a new quarter from the nearest earlier quarter that has a roster.
 */
class QuarterRosterSeeder
{
    /** firstOrCreate the quarter; a freshly created one inherits the previous roster. */
    public function resolve(ClassRecord $record, int $q): ClassRecordQuarter
    {
        $quarter = ClassRecordQuarter::firstOrCreate(
            ['class_record_id' => $record->id, 'quarter' => $q],
            ['is_locked' => false],
        );

        if ($quarter->wasRecentlyCreated) {
            $this->seedIfEmpty($record, $quarter);
        }

        return $quarter;
    }

    /**
     * Copy the active, enrollment-linked students of the nearest earlier quarter
     * into an empty one. Never touches a quarter that already has any roster
     * row (active or not), a locked quarter, or a past-school-year record.
     */
    public function seedIfEmpty(ClassRecord $record, ClassRecordQuarter $quarter): int
    {
        if ($quarter->quarter <= 1 || $quarter->is_locked || ! $record->isCurrentSchoolYear()) {
            return 0;
        }

        $source = $this->sourceFor($quarter);
        if (! $source) {
            return 0;
        }

        return DB::transaction(function () use ($quarter, $source) {
            if (ClassRecordStudent::where('class_record_quarter_id', $quarter->id)->lockForUpdate()->exists()) {
                return 0;
            }

            $rows = ClassRecordStudent::where('class_record_quarter_id', $source->id)
                ->where('is_active', true)
                ->whereNotNull('student_id')
                ->orderBy('sequence_number')
                ->get(['student_id', 'family_name', 'given_name', 'middle_initial', 'sex', 'sequence_number'])
                ->map(fn ($s) => [
                    'class_record_quarter_id' => $quarter->id,
                    'student_id' => $s->student_id,
                    'family_name' => $s->family_name,
                    'given_name' => $s->given_name,
                    'middle_initial' => $s->middle_initial,
                    'sex' => $s->sex,
                    'sequence_number' => $s->sequence_number,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                ->all();

            if ($rows) {
                ClassRecordStudent::insert($rows);
                app(ClassRecordRosterService::class)->resequence($quarter->id);
            }

            return count($rows);
        });
    }

    /** Nearest earlier quarter of the same record that has at least one active student. */
    public function sourceFor(ClassRecordQuarter $quarter): ?ClassRecordQuarter
    {
        return ClassRecordQuarter::where('class_record_id', $quarter->class_record_id)
            ->where('quarter', '<', $quarter->quarter)
            ->whereHas('students', fn ($q) => $q->where('is_active', true)->whereNotNull('student_id'))
            ->orderByDesc('quarter')
            ->first();
    }
}
