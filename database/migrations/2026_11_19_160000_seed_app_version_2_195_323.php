<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sign with a passkey instead of typing your PIN, a date filter on the Gate Pass list, and a Messengerial print fix.
 *
 * xx = 193 (prior, from 2.193.319) + 2 new features = 195.
 * yyy = 319 (prior) + 2 features + 1 fix + 1 improvement = 323.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.195.323')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.195.323',
            'date' => '2026-11-19',
            'remarks' => 'You can now sign documents with your passkey (fingerprint, face or device lock) instead of typing your signing PIN every time. The Gate Pass list has a date filter, and the Messengerial request form and transmittal slip now print one copy per page.',
            'changes' => json_encode([
                'features' => [
                    'Sign with a passkey: if you have two-step sign-in and a passkey, turn on "Sign with a passkey" in Profile → Digital Signature (it asks for your PIN and one passkey tap to switch on). After that, signing a document only needs a tap on your passkey. One tap approves one action, a whole bulk approval in the Approvals Inbox is covered by a single tap, and your PIN is always one click away as a fallback. It turns itself off if you remove your last passkey or an administrator resets your sign-in or signature',
                    'Gate Pass list: filter requests by date range, and search now understands dates',
                ],
                'fixes' => [
                    'Messengerial: the request form and the transmittal slip now print one copy per page',
                ],
                'improvements' => [
                    'Administrators and HR can open My Hazard Pay from the menu to preview what employees will see before the first statements are published',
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
        DB::table('app_versions')->where('version', '2.195.323')->delete();
        DB::table('app_versions')->where('version', '2.193.319')->update(['is_current' => true]);
    }
};
