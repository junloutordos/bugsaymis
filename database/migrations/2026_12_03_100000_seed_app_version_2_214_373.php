<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Approval emails, My Signature Activity, clearer Approvals Inbox and security updates.
 *
 * xx = 212 (prior, from 2.212.368) + 2 new features = 214.
 * yyy = 368 (prior) + 2 features + 1 fix + 2 improvements = 373.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.214.373')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.214.373',
            'date' => '2026-12-03',
            'remarks' => 'Atlas now emails you about approvals, shows your signature activity, and gives more detail in the Approvals Inbox. This release also includes security updates.',
            'changes' => json_encode([
                'features' => [
                    'Approval emails: approvers are emailed when a new item is waiting for them, and requesters are emailed the decision. You can turn email off in your notification preferences',
                    'My Signature Activity: see a record of when your electronic signature was used, export it, and lock your signing if something looks wrong',
                ],
                'fixes' => [
                    'Approvals Inbox: the list now refreshes correctly after you approve or decline, including after bulk approval',
                ],
                'improvements' => [
                    'Approvals Inbox: each item now shows its key dates, schedule and details, on screen and in print',
                    'Security updates: job application documents now open inside Atlas for authorised staff, public forms have usage limits, and system components were updated',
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
        DB::table('app_versions')->where('version', '2.214.373')->delete();
        DB::table('app_versions')->where('version', '2.212.368')->update(['is_current' => true]);
    }
};
