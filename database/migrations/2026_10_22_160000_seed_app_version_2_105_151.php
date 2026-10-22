<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the PHP security update + competition edit / AUH monitor fixes release.
 *
 * xx = 105 (prior, from 2.105.148) + 0 new features = 105.
 * yyy = 148 (prior) + 3 fixes = 151.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.105.151')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.105.151',
            'date' => '2026-10-22',
            'remarks' => 'The system was updated to the latest PHP security release to protect against a newly disclosed critical vulnerability, and two fixes make editing student competitions and the adviser attendance monitor work correctly',
            'changes' => json_encode([
                'features' => [],
                'fixes' => [
                    'Security: the server software was updated to the latest PHP security release and hardened against a critical remote-code-execution vulnerability that was publicly disclosed this week',
                    'Competitions: editing a student competition no longer fails with a validation error',
                    'Subject Attendance Monitor: advisers now see the records of every co-teacher when a subject is shared, such as PEHM',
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
        DB::table('app_versions')->where('version', '2.105.151')->delete();
        DB::table('app_versions')->where('version', '2.105.148')->update(['is_current' => true]);
    }
};
