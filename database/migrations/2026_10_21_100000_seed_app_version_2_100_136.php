<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Work Substitution Plans / in-house activity speakers / Hazard Report Excel / Laboratory
 * Management release.
 *
 * xx = 97 (prior, from 2.97.130) + 3 new features = 100.
 * yyy = 130 (prior) + 2 fixes + 4 improvements = 136.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.100.136')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.100.136',
            'date' => '2026-10-21',
            'remarks' => 'Teachers can now file and sign Work Substitution Plans online, activities with invited speakers can have each speaker evaluated, the Hazard Report downloads as Excel, and Laboratory Management gets a clearer Laboratories table, alongside fixes to teacher attendance taps and SCM grade documents',
            'changes' => json_encode([
                'features' => [
                    'Work Substitution Plans: a teacher who will miss classes files the HRU-34 plan online, with the classes filled in from their schedule, signs it with their PIN, and their supervisor approves it from the plan or the Approvals inbox. Once approved, the absent teacher is excused for those classes and the substitute\'s attendance tap counts for them, and the substitute records Accomplished and Remarks after class',
                    'Activity Management: in-house activities can now list invited speakers. Participants evaluate each speaker (topic and resource person) right after the activity evaluation, and the speaker results appear in the Evaluations tab and in the single-activity and Monitor Excel exports',
                    'Hazard Report: the report can now be downloaded as an Excel workbook, with separate Teaching and Non-Teaching sheets, for review by the Hazard Committee',
                ],
                'fixes' => [
                    'Teacher attendance: tapping in the wrong room now names the room where the class is scheduled, and classes with no room assigned yet can be tapped',
                    'SCM documents: a grade of 2.75 now counts as a low grade, and the packet names the section adviser instead of the grade coordinator',
                ],
                'improvements' => [
                    'Laboratory Management (formerly Science Laboratory): the Laboratories table now shows Building and Floor from the room record, can be filtered by SRS or SRA in-charge, and keeps a single Safety Documents PDF that opens securely in the browser',
                    'ILA monitoring report: the activity title and date of every Independent Learning Activity are now listed under the compliance matrix',
                    'Software Requests: managers now get email and in-app notifications, requesters are told when development starts, and the sidebar shows pending badges',
                    'Admission slips: marking a student Unexcused now requires a reason',
                ],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.100.136')->delete();
        DB::table('app_versions')->where('version', '2.97.130')->update(['is_current' => true]);
    }
};
