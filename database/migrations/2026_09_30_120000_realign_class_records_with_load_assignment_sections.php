<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data repair: a load assignment was re-pointed to another section after the
 * teacher had already created their class record, leaving the record on the
 * old section (so the wizard and AUH monitor treat it as "not created").
 * Moves each such record onto its teacher's single matching assignment
 * section. Ambiguous cases (0 or 2+ candidate sections, or the target already
 * holding a record) are left untouched. Idempotent; data-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $syIds = DB::table('school_years')->where('is_current', true)->pluck('id');

        $records = DB::table('class_records')
            ->whereIn('school_year_id', $syIds)
            ->where('status', '<>', 'archived')
            ->whereNotNull('subject_id')
            ->whereNotNull('section_id')
            ->get(['id', 'school_year_id', 'teacher_id', 'subject_id', 'section_id', 'category_label']);

        foreach ($records as $record) {
            $sections = DB::table('load_assignments')
                ->where('assignment_type', 'teaching')
                ->where('school_year_id', $record->school_year_id)
                ->where('user_id', $record->teacher_id)
                ->where('subject_id', $record->subject_id)
                ->whereNotNull('section_id')
                ->distinct()
                ->pluck('section_id');

            // Already matches an assignment, or nothing/too many to choose from.
            if ($sections->contains($record->section_id) || $sections->count() !== 1) {
                continue;
            }

            $targetId = $sections->first();

            $clash = DB::table('class_records')
                ->where('school_year_id', $record->school_year_id)
                ->where('teacher_id', $record->teacher_id)
                ->where('subject_id', $record->subject_id)
                ->where('section_id', $targetId)
                ->where('status', '<>', 'archived')
                ->where(fn ($q) => $record->category_label === null
                    ? $q->whereNull('category_label')
                    : $q->where('category_label', $record->category_label))
                ->exists();

            $section = DB::table('sections')->where('id', $targetId)->first(['levelid', 'sectionname']);

            if ($clash || ! $section) {
                continue;
            }

            DB::table('class_records')->where('id', $record->id)->update([
                'section_id' => $targetId,
                'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Data repair — the previous (stale) section is intentionally not restored.
    }
};
