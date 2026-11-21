<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Account suspension for administrators, plus a System Settings page (maintenance mode, announcement banner,
 * session security and an email switch).
 *
 * xx = 198 (prior, from 2.198.330) + 2 new features = 200.
 * yyy = 330 (prior) + 2 features + 0 fixes + 0 improvements = 332.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.200.332')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.200.332',
            'date' => '2026-11-21',
            'remarks' => 'Administrators can now suspend an account for a set time or until further notice, and a new System Settings page lets them put the system into maintenance mode and post announcements.',
            'changes' => json_encode([
                'features' => [
                    'Account suspension: administrators can suspend a user from Access Control with a reason and an optional end date. A suspended person is signed out right away and cannot sign in until the suspension ends or is lifted, and they receive an email explaining why',
                    'System Settings: administrators can switch on maintenance mode with a message and countdown, post a site-wide announcement banner, set how long sessions last and how soon an idle person is signed out, and turn outgoing email off. Everything is recorded in the audit trail',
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
        DB::table('app_versions')->where('version', '2.200.332')->delete();
        DB::table('app_versions')->where('version', '2.198.330')->update(['is_current' => true]);
    }
};
