<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Library revisions, Access Control hub and student Class Admission Slip release.
 *
 * xx = 119 (prior, from 2.119.175) + 3 new features = 122.
 * yyy = 175 (prior) + 2 fixes + 1 improvement = 178.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.122.178')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.122.178',
            'date' => '2026-10-26',
            'remarks' => 'A Library dashboard with offline kiosk scanning, a new Access Control page for roles and permissions, and Class Admission Slips for students',
            'changes' => json_encode([
                'features' => [
                    'Library: a new dashboard shows daily visitors by sex, section and grade, the busiest hours, borrowings, overdue books, collection status and the most frequent visitors. The attendance kiosk now also accepts employee IDs and keeps recording scans while the internet is down, then sends them automatically once it is back',
                    'Library: Circulation Services shows how many school days a book is overdue and whether a student is a Regional or City Scholar; books can be found by accession number; collections can be marked Missing, Damaged or Under Repair; and new Most Borrowed Books, Most Frequent Users and Records Management pages let staff export reports and archive returned transactions. The Statistics Report now includes Faculty and Staff visits by sex',
                    'Access Control: one page now manages people, roles and a roles-by-permissions matrix with a simulator and an audit trail. Employees with several roles keep the ability to file and see their own requests, and nobody can approve their own request',
                    'Student Portal: students can now file and track Class Admission Slip requests, attach a supporting file and open their issued slips',
                ],
                'fixes' => [
                    'Work Requests: only authorized staff can now edit a request, and only the Administrator can delete one; previously any employee could',
                    'Class Admission Slips: the Registrar can sign when issuing a slip, so the printed slip now carries the signature',
                ],
                'improvements' => [
                    'WatchTower: the Exceptions card now sits at the bottom of the page',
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
        DB::table('app_versions')->where('version', '2.122.178')->delete();
        DB::table('app_versions')->where('version', '2.119.175')->update(['is_current' => true]);
    }
};
