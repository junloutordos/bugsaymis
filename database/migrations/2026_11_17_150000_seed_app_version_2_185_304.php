<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two-step sign-in with an authenticator app (optional until MIS announces the date), its administration tools,
 * signed Student Conduct packets with signatory sign-offs, and the signed, printable Character Rating sheet.
 *
 * xx = 181 (prior, from 2.181.298) + 4 new features = 185.
 * yyy = 298 (prior) + 4 features + 0 fixes + 2 improvements = 304.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.185.304')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.185.304',
            'date' => '2026-11-17',
            'remarks' => 'Two-step sign-in is here: after you sign in with Google you can add a 6-digit code from an authenticator app on your phone. It stays optional until MIS announces the date it becomes required. Student Conduct packets and the Character Rating sheet are now signed with your PIN',
            'changes' => json_encode([
                'features' => [
                    'Two-step sign-in: add a 6-digit code from an authenticator app (Google Authenticator, Microsoft Authenticator or Authy) from My Profile, keep recovery codes for a lost phone, and tick "Trust this device" to skip the code for 30 days on your own computer. It becomes required only on the date MIS announces, and a short guide explains each step',
                    'Administrators can choose when two-step sign-in becomes required, give time-limited exemptions, reset a lost phone, send reminder emails, and see who has not set it up in Atlas Watchtower',
                    'Student Conduct packets: Submit, Check and Lock now need the signer\'s PIN and signature, and the Registrar, ACIDAA/ACIDSA, SCO, SCO chair, CID Chief and Campus Director sign off from the packet or the Approvals Inbox',
                    'Character Rating sheet: sign and mark it complete with your signature PIN, then print it (PDF) or export it (Excel) with the official header and footer; drafts print marked DRAFT',
                ],
                'fixes' => [],
                'improvements' => [
                    'Signing in is now Google-only: the unused password sign-in and password reset pages were removed',
                    'Sensitive actions such as changing roles, viewing as someone else, signing payroll and exporting student lists ask for a fresh code once you have two-step sign-in',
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
        DB::table('app_versions')->where('version', '2.185.304')->delete();
        DB::table('app_versions')->where('version', '2.181.298')->update(['is_current' => true]);
    }
};
