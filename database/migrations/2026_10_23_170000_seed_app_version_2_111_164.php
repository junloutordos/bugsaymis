<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the part-day class suspensions, Weekly Assessment Tracker corrections and SCM Character Rating release.
 *
 * xx = 110 (prior, from 2.110.160) + 1 new feature = 111.
 * yyy = 160 (prior) + 2 fixes + 2 improvements = 164.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.111.164')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.111.164',
            'date' => '2026-10-23',
            'remarks' => 'Part-day class suspensions, teachers can correct assessment titles and max scores after review, and a clearer Character Rating grid',
            'changes' => json_encode([
                'features' => [
                    'Academic Calendar: a class suspension can now cover only certain hours (for example 8:00 to 12:00 for an activity). Only the classes inside that window are suspended; the rest of the day still needs attendance',
                ],
                'fixes' => [
                    'The Academic Performance Form now names the subject teacher\'s Academic Unit Head automatically from Faculty Loading Academic Units, instead of a typed-in name',
                    'Names printed with titles such as PhD now keep the title as it was entered instead of turning it into capital letters',
                ],
                'improvements' => [
                    'Weekly Assessment Tracker: after a week has been reviewed or approved, teachers can still correct an assessment\'s title or max score; dates and the list of assessments stay locked, the change is noted on the review and no re-review is needed',
                    'Character Rating (SCM): each trait, A to G, now has its own mode column in the grid and the printout, replacing the E, VG and NI summary',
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
        DB::table('app_versions')->where('version', '2.111.164')->delete();
        DB::table('app_versions')->where('version', '2.110.160')->update(['is_current' => true]);
    }
};
