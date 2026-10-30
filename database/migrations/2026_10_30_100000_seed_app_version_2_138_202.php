<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Employee Functions page for heads and the grade-wide Homeroom Coordinator Setup access.
 *
 * xx = 136 (prior, from 2.136.201) + 2 new features = 138.
 * yyy = 201 (prior) + 1 fix = 202. The follow-up fixes to the two new features themselves are not
 * separate user-visible fixes, so they are not counted.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.138.202')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.138.202',
            'date' => '2026-10-30',
            'remarks' => 'Employee Functions for Division Chiefs and Unit Heads, a Non-Teaching function catalogue, and Setup access for Homeroom Coordinators',
            'changes' => json_encode([
                'features' => [
                    'Performance Management: new Employee Functions page where HR, Division Chiefs, Unit Heads and Academic Unit Heads can see and set the Core and Support Functions of the employees they head, with a warning when an employee\'s Core weights do not total 100%. HR can also keep a Non-Teaching catalogue of standard functions and apply them to the staff each one covers, after a preview',
                    'Class Records: a grade-level Homeroom Coordinator can now read the class records of the sections in their grade and edit the Setup of those records, including after the deadline. Scores of assessments that already have scores cannot be changed through Setup, and every Setup change is logged and sent to the teacher as a notice',
                ],
                'fixes' => [
                    'Document Tracking: documents routed to an office or person are now shared on Google Drive only with active school email accounts',
                ],
                'improvements' => [],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.138.202')->delete();
        DB::table('app_versions')->where('version', '2.136.201')->update(['is_current' => true]);
    }
};
