<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ALP approvals in the Approvals Inbox, PIN/passkey signing for ALP, the DSA Chief rule, and the Form 25 page breaks.
 *
 * xx = 200 (prior, from 2.200.335) + 1 new feature = 201.
 * yyy = 335 (prior) + 1 feature + 2 fixes + 1 improvement = 339.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.201.339')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.201.339',
            'date' => '2026-11-23',
            'remarks' => 'Alternative Learning Program approvals now appear in your Approvals Inbox, every ALP signature needs your PIN or passkey, and Form 25 prints without forced page breaks.',
            'changes' => json_encode([
                'features' => [
                    'Approvals Inbox: ALP accreditation packages (review, recommend, accredit) and submitted ALP activities now wait for you in the inbox, where you can sign and approve or return them',
                ],
                'fixes' => [
                    'Alternative Learning Program: the recommending signature now belongs to the Assistant CID Chief for Student Affairs, the same person printed on the forms, so the signature and date always appear on the printout',
                    'Form 25 (Constitution and By-Laws): removed the forced page break before Article IV, long sections now continue onto the next page, and the signatures always stay on the last page with the end of the document',
                ],
                'improvements' => [
                    'Alternative Learning Program: reviewing, recommending, accrediting, certifying and approving are now signed with your signature PIN or passkey, and the next approver is notified',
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
        DB::table('app_versions')->where('version', '2.201.339')->delete();
        DB::table('app_versions')->where('version', '2.200.335')->update(['is_current' => true]);
    }
};
