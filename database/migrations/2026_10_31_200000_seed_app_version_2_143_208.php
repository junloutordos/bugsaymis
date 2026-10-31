<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Committees workspace, Submission Rating Report, Residence Hall clinic referral and nightly monitoring,
 * plus IPCR My Accomplishments linking and admission slip improvements.
 *
 * xx = 139 (prior, from 2.139.205) + 4 new features = 143.
 * yyy = 205 (prior) + 1 fix + 2 improvements = 208.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.143.208')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.143.208',
            'date' => '2026-10-31',
            'remarks' => 'Committees workspace, Submission Rating Report, and online Residence Hall clinic referral and nightly monitoring',
            'changes' => json_encode([
                'features' => [
                    'Committees: a committee workspace with its own access roles, meetings, documents and member terms, a My Committees page for members, and committee-issued issuances that go through approval before release',
                    'Submission Rating Report: a new report for rating submissions by document type, tagged to IPCR',
                    'Residence Hall: the Dormers Clinic Referral is now filled out and tracked online',
                    'Residence Hall: Dorm Nightly Monitoring is now recorded online, covering Headcount, Study Time and Lights Off',
                ],
                'fixes' => [
                    'Messengerial: the requester can still view the received copy of a request after rating it',
                ],
                'improvements' => [
                    'IPCR: accomplishments from My Accomplishments can be linked to your IPCR with a pull dialog, evidence shows on the IPCR pages, and chairs can see the evidence when rating',
                    'Admission slips: quarter tabs, a campus-wide pending queue, and the option to close an absence without a slip',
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
        DB::table('app_versions')->where('version', '2.143.208')->delete();
        DB::table('app_versions')->where('version', '2.139.205')->update(['is_current' => true]);
    }
};
