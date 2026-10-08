<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the SCM manual overrides + Homeroom Attendance compliance release.
 *
 * xx = 82 (prior, from 2.82.096) + 2 new features = 84.
 * yyy = 096 (prior) + 1 fix + 2 improvements = 099.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.84.099')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.84.099',
            'date' => '2026-10-07',
            'remarks' => 'Manual adjustments for the SCM packet, subject-teacher attendance compliance in Homeroom Attendance, and a more polished What\'s New',
            'changes' => json_encode([
                'features' => [
                    'SCM manual adjustments: the adviser, SSD Chief or Administrator can override attendance counts and absence reasons, set a scholar category and add manual discipline cases on a draft packet, with every adjustment listed in an appendix of the packet PDF and Excel',
                    'Homeroom Attendance compliance: monitor whether each subject teacher has logged attendance, send reminders, and count Science Core and elective classes in every student\'s homeroom view',
                ],
                'fixes' => [
                    'Class Record export now numbers assessment columns by date, matching the numbering shown in the app',
                ],
                'improvements' => [
                    'What\'s New has an animated release hero that shows how many features, fixes and improvements the release contains',
                    'Homeroom Attendance Daily, Flag and Activities pages use class-record-style quarter grids, and SCM grades are truncated to two decimals with a cleaner packet page',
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
        DB::table('app_versions')->where('version', '2.84.099')->delete();
        DB::table('app_versions')->where('version', '2.82.096')->update(['is_current' => true]);
    }
};
