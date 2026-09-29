<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the redesigned What's New modal (premium illustrated hero, full
 * grouped change list) and the new automatic per-release notification email
 * to all active employees (features), plus the fix for the Atlas logo not
 * displaying in transactional emails.
 *
 * xx = 67 (prior, from 2.67.081) + 2 new features = 69.
 * yyy = 081 (prior) + 1 fix = 082.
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
        if (DB::table('app_versions')->where('version', '2.69.082')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.69.082',
            'date' => '2026-09-30',
            'remarks' => 'Redesigned the What\'s New modal with a premium illustrated look and added automatic release-notification emails for all active employees',
            'changes' => json_encode([
                'features' => [
                    'Redesigned the What\'s New modal with a premium illustrated hero, a release-themed animation, and the full list of what shipped, not just counts',
                    'Every new release now automatically emails a premium notification to all active employees, linking to the full changelog',
                ],
                'fixes' => [
                    'Fixed the Atlas logo not displaying in transactional emails by embedding it inline instead of linking a remote URL',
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
        DB::table('app_versions')->where('version', '2.69.082')->delete();
        DB::table('app_versions')->where('version', '2.67.081')->update(['is_current' => true]);
    }
};
