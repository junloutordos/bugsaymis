<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dyna, the assistant built into Atlas (questions, role-scoped lookups, confirmed reminders, a pre-filled leave form,
 * optional voice and a daily briefing), with a Calendar message fix and a leave form that can open pre-filled.
 *
 * xx = 167 (prior, from 2.167.270) + 1 new feature = 168.
 * yyy = 270 (prior) + 1 feature + 1 fix + 1 improvement = 273.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.168.273')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.168.273',
            'date' => '2026-11-15',
            'remarks' => 'Meet Dyna, an assistant built into Atlas that explains how Atlas works, looks things up within your role, and prepares tasks for you to confirm',
            'changes' => json_encode([
                'features' => [
                    'Dyna assistant: ask Dyna how a module works, where to find something or what a number means, from the Dyna button at the top of any page (or press Ctrl or Cmd and J). Dyna only uses what your role can already open in Atlas. It can add a reminder to My Calendar and prepare a leave application for you to review, sign with your PIN and submit yourself, always after you confirm, and it never deletes anything. If voice is turned on for you, you can talk to it, and it can give you a short daily briefing of items waiting for your approval, DTR due dates and today\'s events. Dyna is available to the people an administrator has given access to, managed under Dyna Access in Tools',
                ],
                'fixes' => [
                    'My Calendar no longer says your Google sign-in expired when the Google Calendar service itself is unavailable',
                ],
                'improvements' => [
                    'The leave application form can now open already filled in with the leave type and dates when Dyna prepares it for you',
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
        DB::table('app_versions')->where('version', '2.168.273')->delete();
        DB::table('app_versions')->where('version', '2.167.270')->update(['is_current' => true]);
    }
};
