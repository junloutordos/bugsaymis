<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the What's New auto-popup feature shipped this session.
 *
 * xx = 59 (prior, from 2.57.076) + 1 new feature = 60
 * yyy = 76 (prior) unchanged — no fixes/improvements this release.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row
 * already exists in the production DB before the new container's
 * app:version-sync boots — it will find this version already present and
 * just flip is_current, never falling back to an empty-changes entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.60.076')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.60.076',
            'date' => '2026-09-27',
            'remarks' => "Introduced an automatic What's New release announcement.",
            'changes' => json_encode([
                'features' => [
                    "Added a What's New modal that shows the current release's highlights on login/reload, with a link to the full changelog details",
                ],
                'fixes' => [],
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
        DB::table('app_versions')->where('version', '2.60.076')->delete();
        DB::table('app_versions')->where('version', '2.57.076')->update(['is_current' => true]);
    }
};
