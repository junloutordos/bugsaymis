<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the SCM sex-disaggregated report, software request status and WAT approval fix release.
 *
 * xx = 122 (prior, from 2.122.178) + 2 new features = 124.
 * yyy = 178 (prior) + 3 fixes + 1 improvement = 182.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.124.182')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.124.182',
            'date' => '2026-10-27',
            'remarks' => 'Male and female rows in the SCM Summary Report, administrators can update decided software requests, and fixes to WAT approval, ILA compliance remarks and the Approvals Inbox print',
            'changes' => json_encode([
                'features' => [
                    'Student Class Monitoring: the Summary Report now shows Male, Female and Total rows',
                    'Software Requests: administrators can update the status of requests that have already been decided',
                ],
                'fixes' => [
                    'Weekly Assessment Tracker: a week that the Homeroom Coordinator already signed can no longer be blocked at the CID Chief stage by a later save in the Setup tab; the assessment type and major flag now stay as they were when signed',
                    'Summary of ILA Compliance: scholars are now remarked Compliant at 60% or higher',
                    'Approvals Inbox: the printout lists only the approval stage of the person printing it; administrators can print all stages',
                ],
                'improvements' => [
                    'Student Class Monitoring: the character Mode is now labeled as the mode of all teachers, with the vote counts',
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
        DB::table('app_versions')->where('version', '2.124.182')->delete();
        DB::table('app_versions')->where('version', '2.122.178')->update(['is_current' => true]);
    }
};
