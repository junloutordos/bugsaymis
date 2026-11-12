<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Alternative Learning Program: Registrar remarks on officers, a consolidated Calendar of Activities summary,
 * activity planning before accreditation, and corrections to the application/acceptance letters and risk level.
 *
 * xx = 161 (prior, from 2.161.250) + 1 new feature = 162.
 * yyy = 250 (prior) + 3 fixes + 2 improvements = 255.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.162.255')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.162.255',
            'date' => '2026-11-13',
            'remarks' => 'Alternative Learning Program: advisers can plan activities any time, Coordinators get a consolidated Calendar of Activities, and the Registrar can record eligibility remarks for officers',
            'changes' => json_encode([
                'features' => [
                    'Alternative Learning Program: a consolidated Calendar of Activities (PSHS-00-F-DSA-30) now collates every ALP\'s planned activities for a school year or semester, and each activity records its semester, budget and resources',
                ],
                'fixes' => [
                    'Alternative Learning Program: the Application Letter and Acceptance Letter sections now appear in the official order (Introduction first, Closing last) with the official headings',
                    'Alternative Learning Program: the Risk Assessment Plan now offers Low, Medium and High risk levels instead of only Low',
                    'Alternative Learning Program: the Acceptance Letter closing statement now follows PSHS-00-F-DSA-26 instead of being written in the adviser\'s voice',
                ],
                'improvements' => [
                    'Alternative Learning Program: the Registrar can now certify each officer as Verified—Eligible, Verified—Ineligible or Pending Verification, and the remark prints on the Certification of Student Record',
                    'Alternative Learning Program: advisers can plan their activities before accreditation, add one entry after another with Save & add another, edit or delete drafts, and submit all drafts together once accredited',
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
        DB::table('app_versions')->where('version', '2.162.255')->delete();
        DB::table('app_versions')->where('version', '2.161.250')->update(['is_current' => true]);
    }
};
