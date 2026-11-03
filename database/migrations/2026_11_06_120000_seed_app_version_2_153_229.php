<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Partial leave cancellation, Head of Agency leave, admission slip corrections, and DTR fixes.
 *
 * xx = 150 (prior, from 2.150.224) + 3 new features = 153.
 * yyy = 224 (prior) + 3 fixes + 2 improvements = 229.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.153.229')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.153.229',
            'date' => '2026-11-03',
            'remarks' => 'Cancel only some dates of a leave, automatic approval of the Head of Agency leave, and Registrar corrections of admission slips',
            'changes' => json_encode([
                'features' => [
                    'Leave: a leave filed for several days, such as Wellness Leave, can now be cancelled for only the selected dates. The days for those dates are credited back to your leave balance once the cancellation is approved, and the rest of the leave stays',
                    'Leave: the Head of Agency leave is approved automatically once HR certifies the leave credits. HR is notified when it is filed and decides its cancellation requests',
                    'Admission Slips: the Registrar can correct an issued slip or void it. Changes to a slip are recorded with who and why, the signers are asked to sign again, and the print shows when it was corrected',
                ],
                'fixes' => [
                    'DTR: Generate for many employees no longer ends in a timeout. It now runs in the background and you get a notification when it is done',
                    'DTR: employees who report on a holiday or a work suspension are no longer marked late or undertime, and their punches now show on the printed DTR',
                    'Leave: cancelling an approved leave now clears the leave marking from the DTR days',
                ],
                'improvements' => [
                    'DTR: a work suspension shows as WS in the time columns of the DTR and its print, and a whole-day suspension reads Work Suspension',
                    'Admission Slips: a cleaner slip page with quarter tabs, a searchable section list, a single summary strip and signature progress on each issued slip',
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
        DB::table('app_versions')->where('version', '2.153.229')->delete();
        DB::table('app_versions')->where('version', '2.150.224')->update(['is_current' => true]);
    }
};
