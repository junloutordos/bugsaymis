<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phone-friendly screens, icon action buttons and a new pager with a rows-per-page menu.
 *
 * xx = 145 (prior, from 2.145.212) + 1 new feature = 146.
 * yyy = 212 (prior) + 0 fixes + 3 improvements = 215.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.146.215')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.146.215',
            'date' => '2026-11-02',
            'remarks' => 'Easier on your phone, cleaner action buttons, and a rows-per-page menu on lists',
            'changes' => json_encode([
                'features' => [
                    'Lists: choose how many rows you see per page (10, 15, 25, 50 or 100). Atlas remembers your choice for each list',
                ],
                'fixes' => [],
                'improvements' => [
                    'On your phone: tables now show as easy-to-read cards, filters open from the bottom of the screen, pop-up forms slide up from the bottom, and buttons are bigger to tap',
                    'Action buttons in tables are now clean icons that light up when you hover. Point at one to see what it does, and extra actions tuck into a "more" menu',
                    'Page controls on lists are redesigned: you can see which records you are viewing ("Showing 1-15 of 230"), jump to numbered pages, and use large Previous and Next buttons on your phone',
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
        DB::table('app_versions')->where('version', '2.146.215')->delete();
        DB::table('app_versions')->where('version', '2.145.212')->update(['is_current' => true]);
    }
};
