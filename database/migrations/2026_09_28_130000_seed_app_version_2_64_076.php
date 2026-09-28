<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates student withdrawal detection + the redesigned Registrar Analytics
 * dashboard (demographics + geographic map) shipped this session.
 *
 * xx = 62 (prior, from 2.62.076) + 2 new features = 64.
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
        if (DB::table('app_versions')->where('version', '2.64.076')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.64.076',
            'date' => '2026-09-28',
            'remarks' => 'Added student withdrawal detection and a redesigned Registrar Analytics dashboard with demographics and a geographic map',
            'changes' => json_encode([
                'features' => [
                    'Registrar can now identify students who enrolled but were never assigned a section and mark them as Withdrawn, reflected across the Students list, exports, and enrollment analytics',
                    'Registrar Analytics was rebuilt with interactive charts, a new demographics breakdown (sex, age, enrollment type, status mix), and an interactive map showing where enrolled scholars come from nationwide, with drill-down from province to city',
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
        DB::table('app_versions')->where('version', '2.64.076')->delete();
        DB::table('app_versions')->where('version', '2.62.076')->update(['is_current' => true]);
    }
};
