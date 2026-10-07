<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Student Evaluation of Teaching Performance release (evaluation + follow-up).
 *
 * xx = 80 (prior, from 2.80.096) + 2 new features = 82.
 * yyy = 096 (prior) + 0 fixes + 0 improvements = 096.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.82.096')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.82.096',
            'date' => '2026-10-07',
            'remarks' => 'Student Evaluation of Teaching Performance, with post-evaluation conferences, improvement plans and records filing',
            'changes' => json_encode([
                'features' => [
                    'Student Evaluation of Teaching Performance: students rate each of their subject teachers in a supervised session in the Student Portal; the CID opens and closes the period, monitors completion, moderates comments and releases the results, which teachers and Academic Unit Heads receive in Atlas and by email, with result, summary and consolidated reports in PDF and Excel',
                    'Teacher Evaluation Follow-up: post-evaluation conferences, improvement plans agreed by the teacher, confirmed by the Academic Unit Head and approved by the CID Chief, progress tracking with in-app reminders, and filing under R-13-CID-206 with a copy to HR',
                ],
                'fixes' => [],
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
        DB::table('app_versions')->where('version', '2.82.096')->delete();
        DB::table('app_versions')->where('version', '2.80.096')->update(['is_current' => true]);
    }
};
