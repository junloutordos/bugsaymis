<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * My Calendar (full-screen calendar with own events, reminders and optional Google Calendar sync) and the
 * View as feature renamed Proxy.
 *
 * xx = 166 (prior, from 2.166.268) + 1 new feature = 167.
 * yyy = 268 (prior) + 1 feature + 0 fixes + 1 improvement = 270.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.167.270')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.167.270',
            'date' => '2026-11-14',
            'remarks' => 'Atlas now has a full-screen My Calendar where you can add your own events and reminders, with optional two-way sync to your Google Calendar',
            'changes' => json_encode([
                'features' => [
                    'My Calendar: open Calendar from the sidebar for a full-screen month, week, day or agenda view of your leave, travel, activities, requests, documents due and the school calendar together with your own events. Add an event by clicking or dragging on the calendar, or type a title in Quick add; drag an event to reschedule it; set reminders that reach you in Atlas, by email or as a push notification; and choose which calendars to show. You can also connect your own Google Calendar (employees, using your own @crc.pshs.edu.ph account) so your events appear in both places and changes in either one are kept in sync. The My Calendar card on your Dashboard is now a compact month with your next items and a link to the full calendar',
                ],
                'fixes' => [],
                'improvements' => [
                    'View as is now called Proxy and has its own page under Tools, listing every Proxy session with its recorded history',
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
        DB::table('app_versions')->where('version', '2.167.270')->delete();
        DB::table('app_versions')->where('version', '2.166.268')->update(['is_current' => true]);
    }
};
