<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * IPCR progress monitoring and personal items in Document Tracking.
 *
 * xx = 153 (prior, from 2.153.232) + 2 new features = 155.
 * yyy = 232 (prior) + 2 fixes + 0 improvements = 234.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.155.234')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.155.234',
            'date' => '2026-11-06',
            'remarks' => 'IPCR progress monitoring, personal items in Document Tracking, and a Help requests fix',
            'changes' => json_encode([
                'features' => [
                    'IPCR progress monitoring: raters now see how ratees are progressing between target approval and rating. Includes a scoped Progress Monitoring dashboard and per-employee trail with a Monitoring Report PDF, milestones and quantity on My Accomplishments entries, periodic progress reports with On track / At risk / Behind flags, rater notes and coaching sessions, and weekday progress reminders. The official rating stays the only score',
                    'Document Tracking: Records can hand a personal (non-official) item straight to an employee, without OCD review, scanning, or routing. The employee is notified by email',
                ],
                'fixes' => [
                    'Help requests: rows now expand without a page refresh when the list changes',
                    'IPCR progress monitoring: no more false alarms on day one (elapsed time counts from the latest of period start, go-live and approval date), overdue milestones use a softer rule, and tables stack properly on phones',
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
        DB::table('app_versions')->where('version', '2.155.234')->delete();
        DB::table('app_versions')->where('version', '2.153.232')->update(['is_current' => true]);
    }
};
