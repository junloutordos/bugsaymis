<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Connection-lost banner, issuance email delivery column, evaluation rate-limit fix, Module Monitor fix.
 *
 * xx = 143 (prior, from 2.143.208) + 1 new feature = 144.
 * yyy = 208 (prior) + 2 fixes + 1 improvement = 211.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.144.211')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.144.211',
            'date' => '2026-11-01',
            'remarks' => 'Connection-lost banner and email delivery status on the Issuances list',
            'changes' => json_encode([
                'features' => [
                    'Connection banner: a notice now appears when your internet connection drops or the server cannot be reached, and clears once you are back online',
                ],
                'fixes' => [
                    'Teacher evaluation: students on the campus network no longer get blocked by rate limiting while submitting evaluations',
                    'Module Monitor: failed background jobs are now attributed to the correct module',
                ],
                'improvements' => [
                    'Issuances: the list now shows how many emails were sent, failed or are still pending for each issuance, with a filter for issuances that have failed emails',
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
        DB::table('app_versions')->where('version', '2.144.211')->delete();
        DB::table('app_versions')->where('version', '2.143.208')->update(['is_current' => true]);
    }
};
