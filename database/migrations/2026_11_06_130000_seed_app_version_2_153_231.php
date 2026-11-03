<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * DTR checklist prints each employee's approved lunch break.
 *
 * xx = 153 (prior, from 2.153.229) + 0 new features = 153.
 * yyy = 229 (prior) + 1 fix + 1 improvement = 231.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.153.231')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.153.231',
            'date' => '2026-11-03',
            'remarks' => 'The printed DTR checklist now shows each employee\'s approved lunch break',
            'changes' => json_encode([
                'features' => [],
                'fixes' => [
                    'DTR Checklist: the Official Time block now shows the lunch break from the employee\'s approved work schedule instead of always printing 12:00 PM to 1:00 PM. When no valid lunch is on file it still shows 12:00 PM to 1:00 PM',
                ],
                'improvements' => [
                    'DTR Checklist: when a new approved work schedule takes effect within the printed period, the Official Time block now shows both schedules with their date ranges',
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
        DB::table('app_versions')->where('version', '2.153.231')->delete();
        DB::table('app_versions')->where('version', '2.153.229')->update(['is_current' => true]);
    }
};
