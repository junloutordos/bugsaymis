<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the ILA Compliance Summary, bulk approvals and Approvals Inbox redesign release.
 *
 * xx = 108 (prior, from 2.108.154) + 2 new features = 110.
 * yyy = 154 (prior) + 1 fix + 5 improvements = 160.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.110.160')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.110.160',
            'date' => '2026-10-23',
            'remarks' => 'The Summary of ILA Compliance, approving many requests at once, and a faster Approvals Inbox review panel',
            'changes' => json_encode([
                'features' => [
                    'Summary of ILA Compliance: the ACIDAA prepares each section\'s quarterly Independent Learning Activity compliance summary and signs it; the CID Chief and the Campus Director then note it from the Approvals Inbox',
                    'Approvals Inbox: approve several requests of the same type at once with a single signature PIN; anything that cannot be approved is skipped and explained',
                ],
                'fixes' => [
                    'Security: signature PINs now lock after repeated wrong guesses, the student mobile pages and the file viewer are stricter about who can open them, and the system\'s software packages were updated',
                ],
                'improvements' => [
                    'Weekly Assessment Tracker: Homeroom Coordinators and the ACIDAA can still review and sign after the deadline; late weeks are flagged as past due instead of being blocked',
                    'Approvals Inbox: a new review panel with Previous and Next, live pending and overdue counts, an overdue filter and a cleaner tab bar',
                    'Alternative Learning Program: the accreditation package has a new cover page',
                    'The Subject Teacher Attendance Compliance report now carries the official letterhead and footer',
                    'The Atlas logo is now centered in the sidebar',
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
        DB::table('app_versions')->where('version', '2.110.160')->delete();
        DB::table('app_versions')->where('version', '2.108.154')->update(['is_current' => true]);
    }
};
