<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Student profile page, Hazard Report exclusions and a clearer top progress bar.
 *
 * xx = 138 (prior, from 2.138.202) + 1 new feature = 139.
 * yyy = 202 (prior) + 3 improvements = 205.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.139.205')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.139.205',
            'date' => '2026-10-30',
            'remarks' => 'A full Student Profile page, a cleaner Students list, and Hazard Report exclusions',
            'changes' => json_encode([
                'features' => [
                    'Students: each student now has a full profile page, opened by clicking their row, with a photo header and Personal, Family, Background and Enrollment tabs. Authorized staff can edit the record and change the photo from the page, and print the ID card',
                ],
                'fixes' => [],
                'improvements' => [
                    'Students: the list now shows each student\'s photo with their name and PISAY ID, rows open the profile on click, the pager shows the range of students on the page, and the phone layout is easier to read',
                    'Hazard Report: office accounts and faculty on study leave are now left out of the report',
                    'The progress bar at the top of the page while a screen loads is now Atlas blue and a little thicker',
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
        DB::table('app_versions')->where('version', '2.139.205')->delete();
        DB::table('app_versions')->where('version', '2.138.202')->update(['is_current' => true]);
    }
};
