<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Personal Data Sheet moves to CS Form 212 (Revised 2026): Excel, PDF and in-browser print, plus digital signing with a verification QR.
 *
 * xx = 206 (prior, from 2.206.355) + 2 new features = 208.
 * yyy = 355 (prior) + 2 features + 0 fixes + 1 improvement = 358.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.208.358')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.208.358',
            'date' => '2026-11-24',
            'remarks' => 'Your Personal Data Sheet now follows the new CSC CS Form No. 212 (Revised 2026). Export it, download a PDF or print it straight from the MIS, and sign it digitally so every page carries a QR code anyone can scan to verify.',
            'changes' => json_encode([
                'features' => [
                    'Personal Data Sheet: updated to the new CS Form No. 212 (Revised 2026) — export to Excel, download a PDF, or print directly from the MIS using the official layout, with extra pages added automatically when a section runs long',
                    'Personal Data Sheet: sign your PDS digitally with your signature PIN or passkey; every printed page then carries your signature, the date and a small QR code that shows who signed it and whether it is unchanged. If you edit the PDS afterwards, sign it again',
                ],
                'fixes' => [],
                'improvements' => [
                    'Personal Data Sheet: tick "Present" for work, voluntary work and studies that are still ongoing, and record monthly salary, pay grade and step for each job',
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
        DB::table('app_versions')->where('version', '2.208.358')->delete();
        DB::table('app_versions')->where('version', '2.206.355')->update(['is_current' => true]);
    }
};
