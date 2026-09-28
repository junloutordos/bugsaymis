<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the ALP activity calendar and ALP digital-signature wiring shipped
 * this session.
 *
 * xx = 60 (prior, from 2.60.076) + 2 new features = 62
 * yyy = 76 (prior) unchanged — no fixes/improvements this release.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row
 * already exists in the production DB before the new container's
 * app:version-sync boots — it will find this version already present and
 * just flip is_current, never falling back to an empty-changes entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.62.076')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.62.076',
            'date' => '2026-09-28',
            'remarks' => 'Added an ALP activity calendar and digitally signed ALP documents',
            'changes' => json_encode([
                'features' => [
                    "Added a cross-club activity calendar to the Alternative Learning Program module, showing every club's planned, approved, and completed activities in one shared schedule",
                    'ALP accreditation documents, reports, and certificates now show real signature images and a QR code to verify authenticity, for every approval that previously only required a signing PIN',
                ],
                'fixes' => [],
                'improvements' => [],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.62.076')->delete();
        DB::table('app_versions')->where('version', '2.60.076')->update(['is_current' => true]);
    }
};
