<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the in-page guides, the dashboard calendar fix and the email redesign.
 *
 * xx = 111 (prior, from 2.111.164) + 1 new feature = 112.
 * yyy = 164 (prior) + 1 fix + 2 improvements = 167.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.112.167')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.112.167',
            'date' => '2026-10-24',
            'remarks' => 'In-page guides on every page, a cleaner look for Atlas emails, and a more accurate dashboard calendar',
            'changes' => json_encode([
                'features' => [
                    'In-page guides: every page now has an "i" button in the top bar (a small round button on kiosks and public pages) that opens a step-by-step guide for that page. It includes a tour of the main controls on key pages, tick-off steps, and a "Was this helpful?" prompt. Press ? to open it',
                ],
                'fixes' => [
                    'Dashboard calendar now loads the month you are viewing, includes personal items that were missing, and greys out cancelled or declined entries',
                ],
                'improvements' => [
                    'Atlas emails have a new, cleaner look across notifications, approvals and password emails, with the Atlas logo and a single clear action button',
                    'Help Center guides were reviewed against the latest changes, with new guides for teacher evaluations, work substitution plans, and the public pages and kiosks',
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
        DB::table('app_versions')->where('version', '2.112.167')->delete();
        DB::table('app_versions')->where('version', '2.111.164')->update(['is_current' => true]);
    }
};
