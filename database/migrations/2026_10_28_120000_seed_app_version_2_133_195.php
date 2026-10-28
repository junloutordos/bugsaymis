<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Document Tracking scan-filing and Summary of Grading Sheet legend release.
 *
 * xx = 133 (prior, from 2.133.193) + 0 new features = 133.
 * yyy = 193 (prior) + 0 features + 0 fixes + 2 improvements = 195.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.133.195')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.133.195',
            'date' => '2026-10-28',
            'remarks' => 'Scanned external documents are now filed in the Records shared drive, and the Summary of Grading Sheet is easier to read',
            'changes' => json_encode([
                'features' => [],
                'fixes' => [],
                'improvements' => [
                    'Document Tracking: scans and routing slips for external documents are now filed in the Records "External Communications" shared drive, in year and month folders, and are no longer open to anyone with the link',
                    'Summary of Grading Sheet: elective and science core subjects show short subject codes, with a colour legend on the page, the PDF and the Excel export',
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
        DB::table('app_versions')->where('version', '2.133.195')->delete();
        DB::table('app_versions')->where('version', '2.133.193')->update(['is_current' => true]);
    }
};
