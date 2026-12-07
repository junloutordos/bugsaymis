<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Follow-up to 2.227.394: release-email screenshots now display in every mail app, and the WatchTower header uses Atlas Blue.
 *
 * xx = 227 (prior, from 2.227.394) + 0 new features = 227.
 * yyy = 394 (prior) + 0 features + 1 fix + 1 improvement = 396.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.227.396')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.227.396',
            'date' => '2026-12-09',
            'remarks' => 'Release-email screenshots now show in every mail app, and the WatchTower header is in Atlas Blue.',
            'changes' => json_encode([
                'features' => [],
                'fixes' => [
                    'Screenshots in release emails showed as "?" in some mail apps (for example Outlook). They are now sent as JPEG so they display everywhere',
                ],
                'improvements' => [
                    'WatchTower header band now uses Atlas Blue to match the rest of Atlas',
                ],
            ]),
            'highlights' => null,
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.227.396')->delete();
        DB::table('app_versions')->where('version', '2.227.394')->update(['is_current' => true]);
    }
};
