<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SCM subject-teacher signing and the Consolidated Character Rating Report, ALP QMS package signature fixes, a centered loader.
 *
 * xx = 202 (prior, from 2.202.344) + 2 new features = 204.
 * yyy = 344 (prior) + 2 features + 2 fixes + 2 improvements = 350.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.204.350')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.204.350',
            'date' => '2026-11-23',
            'remarks' => 'Subject teachers now sign the Summary of Grading Sheet, the Character Rating has a Consolidated Report, the Alternative Learning Program QMS package shows the officers\' signatures, and the loading animation is centered.',
            'changes' => json_encode([
                'features' => [
                    'SCM Documents: subject teachers now sign the Summary of Grading Sheet themselves before the adviser checks it',
                    'SCM Documents (Character Rating): new Consolidated Character Rating Report with the SCO and SCO Chair signatories and a verification QR code below the signatures',
                ],
                'fixes' => [
                    'Alternative Learning Program: the QMS package now prints the signed ALP President (or Prime Minister) and Treasurer signatures and the verification QR code, as the individual forms already did',
                    'Alternative Learning Program: the Officer Certification form now always shows the Campus Registrar\'s name, and her signature appears only when she certified',
                ],
                'improvements' => [
                    'SCM Documents: the Report on Low Grade now prints the subject teacher and adviser names with their digital signatures',
                    'The loading animation is now centered, with a softer orbiting trail and a pulse on each heartbeat',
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
        DB::table('app_versions')->where('version', '2.204.350')->delete();
        DB::table('app_versions')->where('version', '2.202.344')->update(['is_current' => true]);
    }
};
