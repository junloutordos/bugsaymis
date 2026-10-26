<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Teacher Evaluation campus-network rule, Messengerial combined print and Trip Ticket print release.
 *
 * xx = 116 (prior, from 2.116.172) + 3 new features = 119.
 * yyy = 172 (prior) + 1 fix + 2 improvements = 175.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.119.175')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.119.175',
            'date' => '2026-10-26',
            'remarks' => 'Students evaluate teachers on the campus network after an anonymity briefing, and the Messengerial forms and the Trip Ticket now print as the official QMS forms',
            'changes' => json_encode([
                'features' => [
                    'Teacher Evaluation: students can now evaluate their teachers only while on the campus network, and must first read a short briefing on anonymity, the instructions and the rating scale and agree to it. The CID can switch the campus-only rule off for a period if needed',
                    'Messengerial Request: the Request for Messengerial Services (RMU-04) and the Transmittal Slip (RMU-05) now print together on one A4 page, twice (copy and duplicate), following the official QMS forms. The extra OCD approval step is removed, since the Division Chief approves and Records then processes the request',
                    'Vehicle Request: the approved request now prints with its Trip Ticket in the same PDF',
                ],
                'fixes' => [
                    'Notifications for class record attendance reminders, assessment deletion requests and the approvals inbox now open the class record page instead of showing raw data',
                ],
                'improvements' => [
                    'Error reports: reporters whose reports were resolved earlier now get a single message listing all of them, instead of one message per report',
                    'What\'s New: a new Atlas Blue look with a gift box that opens to reveal the release',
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
        DB::table('app_versions')->where('version', '2.119.175')->delete();
        DB::table('app_versions')->where('version', '2.116.172')->update(['is_current' => true]);
    }
};
