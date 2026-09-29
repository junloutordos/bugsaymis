<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the redesigned Atlas login page plus the Registrar Analytics
 * printable breakdown/card search/non-Caraga province listing (features),
 * and the accompanying Registrar Analytics map/print fixes shipped this
 * session.
 *
 * xx = 64 (prior, from 2.64.076) + 3 new features = 67.
 * yyy = 76 (prior) + 5 fixes/improvements = 81.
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
        if (DB::table('app_versions')->where('version', '2.67.081')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.67.081',
            'date' => '2026-09-29',
            'remarks' => 'Redesigned the Atlas login page and extended Registrar Analytics with a printable geographic breakdown, card search, and map fixes',
            'changes' => json_encode([
                'features' => [
                    'Redesigned the Atlas login page with a premium split-screen layout, a custom system illustration, and refreshed branding',
                    'Registrar Analytics: added a printable geographic breakdown report and card search',
                    'Registrar Analytics: the map\'s overlay panel now also lists non-Caraga provinces',
                ],
                'fixes' => [],
                'improvements' => [
                    'Registrar Analytics: print signature block, 30-scholar section cap, Caraga map tint, and a clickable unmatched-count',
                    'Registrar Analytics: fills in missing HUC boundaries on the map instead of showing a plain marker',
                    'Registrar Analytics: fullscreen map graphics and Caraga region overlay panel fixes',
                    'Registrar Analytics: map no longer renders above modals, unified blue palette, and combined address display',
                    'Registrar Analytics: assorted dashboard corrections and geographic map improvements',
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
        DB::table('app_versions')->where('version', '2.67.081')->delete();
        DB::table('app_versions')->where('version', '2.64.076')->update(['is_current' => true]);
    }
};
