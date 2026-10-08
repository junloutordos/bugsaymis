<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Software Requests + class record ACIDAA sign-off release.
 *
 * xx = 84 (prior, from 2.84.099) + 2 new features = 86.
 * yyy = 099 (prior) + 0 fixes + 0 improvements = 099.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.86.099')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.86.099',
            'date' => '2026-10-07',
            'remarks' => 'Software Requests for asking for new modules and changes, and an ACIDAA check in the class record sign-off',
            'changes' => json_encode([
                'features' => [
                    'Software Requests: employees can ask for a new module, an enhancement or a modification, attach a flowchart and follow the request until it is released, while the MIS administrator reviews an AI-assisted analysis and decides what gets built',
                    'Class record sign-off adds a check by the Assistant CID Chief for Academic Affairs between the AUH and the CID Chief, with a fourth signatory on the PDF and Excel footers',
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
        DB::table('app_versions')->where('version', '2.86.099')->delete();
        DB::table('app_versions')->where('version', '2.84.099')->update(['is_current' => true]);
    }
};
