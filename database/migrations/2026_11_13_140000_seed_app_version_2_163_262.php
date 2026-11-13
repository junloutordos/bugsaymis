<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hazard Pay becomes its own module with committee review, plus a corrected hazard computation and five fixes.
 *
 * xx = 162 (prior, from 2.162.255) + 1 new feature = 163.
 * yyy = 255 (prior) + 5 fixes + 2 improvements = 262.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.163.262')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.163.262',
            'date' => '2026-11-13',
            'remarks' => 'Hazard Pay is now its own module under Human Resource: the Hazard Allowance Committee reviews and endorses each period, and hazard exposure now counts only the time spent in campus',
            'changes' => json_encode([
                'features' => [
                    'Hazard Pay: a new module under Human Resource with an overview and readiness checklist, the hazard report, a read-only view of employees\' DTRs, risk levels, and a review and endorsement step in which every member of the Hazard Allowance Committee (taken from Committee Assignment) endorses each period before it is final',
                ],
                'fixes' => [
                    'Emailed Approve and Decline buttons for gate passes and other requests no longer lead to a "forbidden" page, and the Approvals inbox no longer refuses gate pass decisions for Division Chiefs',
                    'Leave applications of staff in a division headed by the Campus Director now skip the Division Chief step instead of getting stuck',
                    'The Approvals inbox no longer crashes for Division Chiefs and no longer offers them leave that is still waiting for HR',
                    'Alternative Learning Program: the Certification of Student Record (DSA-28) now prints the Registrar\'s decision for officers certified before remarks existed',
                    'Admission slips: approving a request whose dates are all already covered no longer asks for an Excused status',
                ],
                'improvements' => [
                    'Hazard report: a day now counts by the hours actually spent in campus within the employee\'s official time (6 hours or more = 1, 4 to under 6 = 0.5, under 4 = 0, at most 8 hours a day); gate pass time is no longer deducted twice, remarks show the in-campus hours and the actual gate pass out and in times, and a new "Days not in Campus" column appears in the report, PDF and Excel',
                    'Error Reports: managers now see a sidebar badge counting the reports that are still open',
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
        DB::table('app_versions')->where('version', '2.163.262')->delete();
        DB::table('app_versions')->where('version', '2.162.255')->update(['is_current' => true]);
    }
};
