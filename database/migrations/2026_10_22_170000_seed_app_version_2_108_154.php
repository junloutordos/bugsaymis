<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the new Atlas logo, Character Rating cell overrides and attendance activity-day release.
 *
 * xx = 105 (prior, from 2.105.151) + 3 new features = 108.
 * yyy = 151 (prior) + 3 features + 0 fixes = 154.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.108.154')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.108.154',
            'date' => '2026-10-22',
            'remarks' => 'Atlas has a new logo and a refreshed blue look, advisers can correct individual teacher ratings in the Character Rating, and activity days no longer count as suspected cuts',
            'changes' => json_encode([
                'features' => [
                    'Character Rating: advisers can change a subject teacher\'s rating for any trait, or fill in a missing one, with a recorded reason; the Overall rating and the packet update to match',
                    'Academic Calendar: activity days can now be marked so that days with homeroom but no subject classes are not counted as suspected cuts',
                    'Class Records: teachers are now alerted when a student is marked absent in their subject but present in homeroom on the same day',
                ],
                'fixes' => [],
                'improvements' => [
                    'A new Atlas logo and a refreshed blue color scheme across the system, its emails and the browser icon',
                    'A redesigned sign-in page',
                    'Attendance counts in the SCM packet now flag unexcused tardies, cuts and absences',
                    'SCM attendance adjustments that simply repeat the system\'s own count are now flagged and can be removed',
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
        DB::table('app_versions')->where('version', '2.108.154')->delete();
        DB::table('app_versions')->where('version', '2.105.151')->update(['is_current' => true]);
    }
};
