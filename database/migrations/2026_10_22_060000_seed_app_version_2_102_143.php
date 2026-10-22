<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Teachers by Grade Level report / SCM grade release / ALL CAPS student names release.
 *
 * xx = 100 (prior, from 2.100.136) + 2 new features = 102.
 * yyy = 136 (prior) + 2 fixes + 3 improvements + 2 features = 143.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.102.143')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.102.143',
            'date' => '2026-10-22',
            'remarks' => 'Student names now appear in ALL CAPS everywhere, SCM grades are shown to students only after they are released, and Faculty Loading gets a Teachers by Grade Level report',
            'changes' => json_encode([
                'features' => [
                    'Faculty Loading: a new Teachers by Grade Level report lists the teachers handling each grade level, and downloads as PDF or Excel',
                    'SCM documents: the Registrar and CID Chief can now release a locked packet\'s grades to students, who see their grades in AtlasGo and the student portal only after release',
                ],
                'fixes' => [
                    'Class Record: the Final Grades tab is removed, the transcript uses each quarter\'s own grading option, and compliance subjects no longer count toward the GWA',
                    'Homeroom: the RAP and roster lists now show boys first, then girls, each in alphabetical order',
                ],
                'improvements' => [
                    'Student names: names are now stored and shown in ALL CAPS across the system, including records, reports, PDFs and exports',
                    'Class Record: the grading option editor shows the exact weight total and warns when it is not exactly 100%',
                    'SCM documents: the Summary Report is available while a packet is still tentative, and elective pools are hidden from the packets index',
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
        DB::table('app_versions')->where('version', '2.102.143')->delete();
        DB::table('app_versions')->where('version', '2.100.136')->update(['is_current' => true]);
    }
};
