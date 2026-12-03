<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ALP certificates, anecdotal reports and downloadables (SWR-2026-0062..0072), Approvals Inbox fix and security updates.
 *
 * xx = 214 (prior, from 2.214.373) + 3 new features = 217.
 * yyy = 373 (prior) + 3 features + 2 fixes + 3 improvements = 381.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.217.381')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.217.381',
            'date' => '2026-12-03',
            'remarks' => 'New ALP certificates, anecdotal reports and downloadables, an Approvals Inbox fix, and security updates.',
            'changes' => json_encode([
                'features' => [
                    'ALP completion certificates: issued by the adviser, approved by the coordinator and CID Chief, then downloadable by the student',
                    'ALP anecdotal reports: signed by the adviser and the parent or guardian through a secure link, then noted by the CID Chief',
                    'ALP downloadables: shared files for advisers and coordinators, with a Reports menu on the ALP page',
                ],
                'fixes' => [
                    'Approvals Inbox: it no longer shows empty after you approve the last overdue item',
                    'ALP printed forms: removed unnecessary page breaks and gaps',
                ],
                'improvements' => [
                    'ALP reports: signed in a set order for a chosen period, with a new attendance infractions report and a Not Applicable financial report',
                    'ALP notices: remove attachments or delete a notice, with a reason kept on record',
                    'Security updates: tighter access to health records and safeguards on public kiosks and sign-ins',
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
        DB::table('app_versions')->where('version', '2.217.381')->delete();
        DB::table('app_versions')->where('version', '2.214.373')->update(['is_current' => true]);
    }
};
