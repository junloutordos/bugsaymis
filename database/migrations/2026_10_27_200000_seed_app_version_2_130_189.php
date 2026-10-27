<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Flag Ceremony/Retreat admission slips and Division Chief gate pass release.
 *
 * xx = 129 (prior, from 2.129.188) + 1 new feature = 130.
 * yyy = 188 (prior) + 1 fix = 189.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.130.189')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.130.189',
            'date' => '2026-10-27',
            'remarks' => 'Class Admission Slips for Flag Ceremony and Retreat absences and tardies, plus Division Chiefs can now file their own Gate Pass',
            'changes' => json_encode([
                'features' => [
                    'Homeroom Attendance: Flag Ceremony and Flag Retreat absences and tardies now need a Class Admission Slip. A same-day whole-day absence or tardy slip also covers the flag records it overlaps (a tardy slip covers the Ceremony only), and the adviser\'s grid shows each cell\'s slip status and locks the ones already resolved',
                ],
                'fixes' => [
                    'Gate Pass: Division Chiefs can now see the New Gate Pass button and file their own gate pass, which goes straight to the Campus Director, and can print or request cancellation of it. Gate pass lists and edits are also now limited to the owner, the requester\'s Division Chief and HR/OCD/Administrator',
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
        DB::table('app_versions')->where('version', '2.130.189')->delete();
        DB::table('app_versions')->where('version', '2.129.188')->update(['is_current' => true]);
    }
};
