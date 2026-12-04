<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Atlas Blue email and QR verification redesign; signature PIN or passkey required.
 *
 * xx = 217 (prior, from 2.217.381) + 1 new feature = 218.
 * yyy = 381 (prior) + 1 feature + 0 fixes + 1 improvement = 383.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.218.383')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.218.383',
            'date' => '2026-12-04',
            'remarks' => 'A new look for Atlas emails and QR verification pages. Every digital signature now needs your signature PIN or passkey.',
            'changes' => json_encode([
                'features' => [
                    'New look for Atlas emails and for the pages that open when you scan a document or ID QR code',
                ],
                'fixes' => [],
                'improvements' => [
                    'Signing is more secure: every digital signature, including when you file a request, now needs your signature PIN or passkey. If you have none yet, set your PIN under Profile, Signature. Approve links in emails now ask you to sign in first.',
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
        DB::table('app_versions')->where('version', '2.218.383')->delete();
        DB::table('app_versions')->where('version', '2.217.381')->update(['is_current' => true]);
    }
};
