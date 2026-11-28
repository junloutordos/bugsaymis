<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Atlas can be installed as a desktop app on Windows and macOS, and the Work Experience Sheet PDF follows the official
 * CSC layout.
 *
 * xx = 211 (prior, from 2.211.366) + 1 new feature = 212.
 * yyy = 366 (prior) + 1 feature + 0 fixes + 1 improvement = 368.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.212.368')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.212.368',
            'date' => '2026-11-28',
            'remarks' => 'You can now install Atlas as a desktop app on your Windows or Mac computer, and the Work Experience Sheet now follows the official CSC layout.',
            'changes' => json_encode([
                'features' => [
                    'Atlas desktop app: install Atlas on your Windows or Mac computer and open it in its own window. After you sign in, use the install card at the bottom right, or open Help and choose "Install desktop app". Chrome and Edge install it with a button; in Safari (macOS Sonoma or later) Atlas shows you how to add it to your Dock. It still needs an internet connection',
                ],
                'fixes' => [],
                'improvements' => [
                    'Personal Data Sheet: the Work Experience Sheet PDF now follows the official CSC layout and lists your most recent job first',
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
        DB::table('app_versions')->where('version', '2.212.368')->delete();
        DB::table('app_versions')->where('version', '2.211.366')->update(['is_current' => true]);
    }
};
