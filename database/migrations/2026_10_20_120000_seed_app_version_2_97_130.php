<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the admission slip signatures / class record list filters / adviser report cancellation release.
 *
 * xx = 94 (prior, from 2.94.125) + 3 new features = 97.
 * yyy = 125 (prior) + 5 fixes + 0 improvements = 130.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.97.130')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.97.130',
            'date' => '2026-10-20',
            'remarks' => 'Admission slips can now be digitally signed with a PIN, the class record list is paginated with grade level, section and academic unit filters, and advisers can cancel a submitted attendance report, alongside fixes to class record rosters and score saving',
            'changes' => json_encode([
                'features' => [
                    'Admission slips: the registrar, health, guidance, adviser and subject teachers now sign each slip digitally with their PIN, and a new For Signatures page lists the slips waiting on you',
                    'Class records: the list is now paginated (15 per page) with filters for grade level, section and academic unit, and search covers every page',
                    'Homeroom attendance: an adviser can cancel a submitted attendance and punctuality report to correct it',
                ],
                'fixes' => [
                    'Class record rosters: late-added, transferred and elective students now stay in alphabetical order instead of landing at the bottom',
                    'Class records: an outdated draft saved in the browser no longer blocks every score from saving',
                    'Class records: the list badge now shows the quarter approval progress instead of a stored Draft',
                    'SCM documents: grades now follow the quarter\'s own grading option and graded assessments, so students no longer show 0% / 5.0',
                    'Admission slips: subject-only offenses are ticked correctly, the real registrar and section adviser are named, and teachers print two per row',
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
        DB::table('app_versions')->where('version', '2.97.130')->delete();
        DB::table('app_versions')->where('version', '2.94.125')->update(['is_current' => true]);
    }
};
