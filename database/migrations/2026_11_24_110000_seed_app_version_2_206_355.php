<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Approval reminder at sign-in, Life Coach / Dorm Manager sign-offs on the Report on Low Grade, SCM PDF fixes, PMS signatures.
 *
 * xx = 204 (prior, from 2.204.350) + 2 new features = 206.
 * yyy = 350 (prior) + 2 features + 2 fixes + 1 improvement = 355.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.206.355')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.206.355',
            'date' => '2026-11-24',
            'remarks' => 'A sign-in reminder now tells approvers what is waiting in their Approvals Inbox, the Report on Low Grade gains Life Coach and Dorm Manager sign-offs, and full SCM packet PDFs open again once fully signed.',
            'changes' => json_encode([
                'features' => [
                    'Approvals Inbox: when you sign in, or first open the MIS each day, a reminder summarises what is waiting for your action by category, with how many are overdue and a button straight to your inbox',
                    'SCM Documents: the Report on Low Grade now carries Life Coach (by grade level) and Dorm Manager (by sex, dormers only) sign-offs after the adviser\'s check',
                ],
                'fixes' => [
                    'SCM Documents: opening the full record of a fully signed packet no longer fails with a server error',
                    'SCM Documents: the signature count under each page\'s QR code now counts only the signatories printed on that page',
                ],
                'improvements' => [
                    'PMS (ICT equipment schedules): signatures now show on the schedule page and the printable view, and Export PDF opens in a new tab',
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
        DB::table('app_versions')->where('version', '2.206.355')->delete();
        DB::table('app_versions')->where('version', '2.204.350')->update(['is_current' => true]);
    }
};
