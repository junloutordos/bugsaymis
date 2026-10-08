<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the quarterly class record approval release.
 *
 * xx = 86 (prior, from 2.86.099) + 1 new feature = 87.
 * yyy = 099 (prior) + 3 fixes + 3 improvements = 105.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.87.105')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.87.105',
            'date' => '2026-10-08',
            'remarks' => 'Class records are now approved quarter by quarter, locked once approved, and reopened only through an approved unlock request',
            'changes' => json_encode([
                'features' => [
                    'Class records are approved one quarter at a time: after a quarter ends the teacher submits it with a signature PIN and it locks. The Academic Unit Head, the Assistant CID Chief for Academic Affairs (when assigned) and the CID Chief then each check and sign it from the Approvals inbox, and the CID Chief\'s approval completes it. A quarter can be returned to the teacher with a reason or withdrawn before anyone signs it. To change an approved quarter, the teacher files an unlock request that goes through the same approvers, and later quarters that build on it reopen with it; administrators can unlock immediately with a logged reason. Overdue approvals trigger reminders and escalation to the CID Chief, and printed and exported class records show each quarter\'s own signatures with a verification QR',
                ],
                'fixes' => [
                    'Adding an attendance date no longer fails with a not-found error when the quarter had not been opened yet',
                    'Removing an assessment is no longer blocked by scores that were entered and then cleared',
                    'Subject Absent and Tardy marks with no homeroom record now reach the Registrar admission-slip queue',
                ],
                'improvements' => [
                    'A new quarter now starts with the previous quarter\'s roster',
                    'Admission slips are issued once per student per day, covering every subject affected that day',
                    'Class Record Monitoring and the class records list show the approval state of each quarter, with filters for overdue approvals and quarters that have no approver',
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
        DB::table('app_versions')->where('version', '2.87.105')->delete();
        DB::table('app_versions')->where('version', '2.86.099')->update(['is_current' => true]);
    }
};
