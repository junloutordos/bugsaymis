<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data repair: some elective load assignments and class records were created
 * with section_id NULL, so the WAT (which pools by section_id) never showed
 * their assessments. Attaches each to its subject's synthetic section
 * ("ELEC-" + subject code) for the same school year. Skipped when that
 * section doesn't exist or the target already holds the same teacher/subject
 * record. Idempotent; data-only; current school year only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $syIds = DB::table('school_years')->where('is_current', true)->pluck('id');

        $subjects = DB::table('subjects')->where('subject_type', 'elective')->get(['id', 'code'])->keyBy('id');

        $sectionFor = function (int $subjectId, int $syId) use ($subjects) {
            $code = $subjects[$subjectId]->code ?? null;

            return $code ? DB::table('sections')
                ->where('sectionname', 'ELEC-'.$code)
                ->where(fn ($q) => $q->where('school_year_id', $syId)->orWhere('syid', $syId))
                ->value('id') : null;
        };

        $assignments = DB::table('load_assignments')
            ->whereIn('school_year_id', $syIds)
            ->whereNull('section_id')
            ->whereIn('subject_id', $subjects->keys())
            ->get(['id', 'subject_id', 'school_year_id']);

        foreach ($assignments as $row) {
            if ($sectionId = $sectionFor((int) $row->subject_id, (int) $row->school_year_id)) {
                DB::table('load_assignments')->where('id', $row->id)->update(['section_id' => $sectionId]);
            }
        }

        $records = DB::table('class_records')
            ->whereIn('school_year_id', $syIds)
            ->whereNull('section_id')
            ->where('status', '<>', 'archived')
            ->whereIn('subject_id', $subjects->keys())
            ->get(['id', 'subject_id', 'school_year_id', 'teacher_id', 'category_label']);

        foreach ($records as $record) {
            $sectionId = $sectionFor((int) $record->subject_id, (int) $record->school_year_id);
            if (! $sectionId) {
                continue;
            }

            $clash = DB::table('class_records')
                ->where('school_year_id', $record->school_year_id)
                ->where('teacher_id', $record->teacher_id)
                ->where('subject_id', $record->subject_id)
                ->where('section_id', $sectionId)
                ->where('status', '<>', 'archived')
                ->where(fn ($q) => $record->category_label === null
                    ? $q->whereNull('category_label')
                    : $q->where('category_label', $record->category_label))
                ->exists();

            if (! $clash) {
                $section = DB::table('sections')->where('id', $sectionId)->first(['levelid', 'sectionname']);
                DB::table('class_records')->where('id', $record->id)->update([
                    'section_id' => $sectionId,
                    'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
                ]);
            }
        }
    }

    public function down(): void
    {
        // Data repair; the original NULLs are not recoverable and not wanted.
    }
};
