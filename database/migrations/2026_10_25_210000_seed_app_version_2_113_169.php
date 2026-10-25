<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates student schedule emails for approved Weekly Assessment Trackers and the Module Monitor refresh.
 *
 * xx = 112 (prior, from 2.112.167) + 1 new feature = 113.
 * yyy = 167 (prior) + 1 fix + 1 improvement = 169.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.113.169')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.113.169',
            'date' => '2026-10-25',
            'remarks' => 'Students get their weekly assessment schedule by email, and the Module Monitor covers every module',
            'changes' => json_encode([
                'features' => [
                    'Students now receive an email with their own assessment schedule for the week once the CID Chief approves their section\'s Weekly Assessment Tracker. It lists each day\'s assessments with the time, subject, type, and whether it is graded or major, and only includes assessments the student takes. It is sent when the approval happens on or before the Monday of that week.',
                ],
                'fixes' => [
                    'Module Monitor: opening a module no longer leaves an empty card when it is slow to load. The details open much faster, show the module\'s information while loading, and offer a Try again button if something goes wrong',
                ],
                'improvements' => [
                    'Module Monitor now tracks all 83 modules with working links, up-to-date integrations, and failed background jobs matched to the module they belong to',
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
        DB::table('app_versions')->where('version', '2.113.169')->delete();
        DB::table('app_versions')->where('version', '2.112.167')->update(['is_current' => true]);
    }
};
