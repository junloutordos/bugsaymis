<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * My DTR shows the Pen entry button on every row.
 *
 * xx = 153 (prior, from 2.153.231) + 0 new features = 153.
 * yyy = 231 (prior) + 1 fix + 0 improvements = 232.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.153.232')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.153.232',
            'date' => '2026-11-03',
            'remarks' => 'My DTR now shows a clear Pen entry button on every day',
            'changes' => json_encode([
                'features' => [],
                'fixes' => [
                    'My DTR: the Pen entry button is now a labelled button on every day, including days with complete punches, so it is easy to find. On submitted or HR-locked days it stays visible but greyed out with the reason. Days with all punches recorded only allow a penned entry for official travel',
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
        DB::table('app_versions')->where('version', '2.153.232')->delete();
        DB::table('app_versions')->where('version', '2.153.231')->update(['is_current' => true]);
    }
};
