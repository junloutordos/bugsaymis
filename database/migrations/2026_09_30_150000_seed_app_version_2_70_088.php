<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the redesigned main app layout (feature), the server-side Google
 * sign-in security fix, the class-record fixes (monitoring after a load
 * section change, duplicate roster rows, recreated ILA dates), and the online
 * punch and dashboard polish (improvements).
 *
 * xx = 69 (prior, from 2.69.082) + 1 new feature = 70.
 * yyy = 082 (prior) + 4 fixes + 2 improvements = 088.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row
 * already exists in the production DB before the new container's
 * app:version-sync boots.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.70.088')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.70.088',
            'date' => '2026-09-30',
            'remarks' => 'Redesigned app navigation, safer Google sign-in, and fixes to class record monitoring, rosters and ILA dates',
            'changes' => json_encode([
                'features' => [
                    'Redesigned the main app layout with a remembered sidebar state, a compact flyout rail, and new help and account menus',
                ],
                'fixes' => [
                    'Closed a sign-in security gap: Google sign-in now runs through a secure server-side flow that verifies your PSHS-CRC account before logging you in',
                    'Fixed class records showing as not created in Academic Unit Head monitoring after a load assignment moved to another section',
                    'Fixed duplicate student rows appearing in a class record roster',
                    'Fixed recreated ILA dates bringing back old data',
                ],
                'improvements' => [
                    'Improved the face-verified online punch experience and reliability',
                    'Polished the dashboard with cleaner labels and a calmer look',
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
        DB::table('app_versions')->where('version', '2.70.088')->delete();
        DB::table('app_versions')->where('version', '2.69.082')->update(['is_current' => true]);
    }
};
