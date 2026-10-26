<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Character Rating mode, error report updates and cancellation request release.
 *
 * xx = 113 (prior, from 2.113.169) + 3 new features = 116.
 * yyy = 169 (prior) + 3 features + 0 fixes = 172.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.116.172')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.116.172',
            'date' => '2026-10-26',
            'remarks' => 'Advisers can set each Character Rating mode, people who report an error are kept informed, and leave and gate pass cancellation requests reach the Approvals Inbox',
            'changes' => json_encode([
                'features' => [
                    'Character Rating: advisers can now set the mode of each trait (A to G) for a scholar. Every mode shows a single value, the adviser\'s choice is marked with an asterisk with the reason, and the overall rating follows it. The subject teachers\' own ratings are never changed',
                    'Error reports: when you report an error you now get a confirmation, and you are notified in Atlas and by email when the MIS team starts working on it, resolves it, or reopens it. Any note the team leaves is included, and you can still follow everything under My Error Reports',
                    'Approvals Inbox: leave and gate pass cancellation requests now have their own tabs for the Division Chief, Administrators and HR, and the people who must act on them are notified by Atlas and email',
                ],
                'fixes' => [],
                'improvements' => [
                    'Student Portal: a new look with the Atlas login, a mobile bottom navigation bar, and a dashboard that puts the open Teacher Evaluation first',
                    'Login page, Developers page and your personal dashboard have a refreshed Atlas look, and the Help guide button is now labelled "How this Module Works"',
                    'Atlas WatchTower: a clearer layout, readable durations in minutes, the modules each user recently visited, and a card showing who has signed in to AtlasGo',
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
        DB::table('app_versions')->where('version', '2.116.172')->delete();
        DB::table('app_versions')->where('version', '2.113.169')->update(['is_current' => true]);
    }
};
