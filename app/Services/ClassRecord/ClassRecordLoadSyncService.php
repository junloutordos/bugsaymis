<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\Section;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a teacher's class record(s) attached to their load assignment when
 * Faculty Loading re-points that assignment to a different section. The
 * wizard and the AUH monitor both match records to assignments on
 * teacher + subject + section, so a stale section_id makes a real record
 * look "not created".
 */
class ClassRecordLoadSyncService
{
    public function syncSectionChange(LoadAssignment $assignment, ?int $oldSectionId): void
    {
        $newSectionId = $assignment->section_id ? (int) $assignment->section_id : null;

        if (! $assignment->isTeaching()
            || ! $assignment->subject_id
            || ! $oldSectionId
            || ! $newSectionId
            || $oldSectionId === $newSectionId
        ) {
            return;
        }

        // Another assignment (e.g. the other term) still holds the old pairing,
        // so the record legitimately still belongs there.
        $oldPairingStillAssigned = LoadAssignment::teaching()
            ->where('id', '<>', $assignment->id)
            ->where('user_id', $assignment->user_id)
            ->where('school_year_id', $assignment->school_year_id)
            ->where('subject_id', $assignment->subject_id)
            ->where('section_id', $oldSectionId)
            ->exists();
        if ($oldPairingStillAssigned) {
            return;
        }

        $section = Section::find($newSectionId);
        if (! $section) {
            return;
        }

        $records = $this->recordsAt($assignment, $oldSectionId)->get();

        foreach ($records as $record) {
            $clash = $this->recordsAt($assignment, $newSectionId)
                ->where('category_label', $record->category_label)
                ->exists();

            if ($clash) {
                Log::warning('Class record not moved with load assignment: target section already has a record.', [
                    'class_record_id' => $record->id,
                    'load_assignment_id' => $assignment->id,
                    'from_section_id' => $oldSectionId,
                    'to_section_id' => $newSectionId,
                ]);

                continue;
            }

            $record->update([
                'section_id' => $newSectionId,
                'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            ]);
        }
    }

    private function recordsAt(LoadAssignment $assignment, int $sectionId)
    {
        return ClassRecord::where('school_year_id', $assignment->school_year_id)
            ->where('teacher_id', $assignment->user_id)
            ->where('subject_id', $assignment->subject_id)
            ->where('section_id', $sectionId)
            ->where('status', '<>', 'archived');
    }
}
