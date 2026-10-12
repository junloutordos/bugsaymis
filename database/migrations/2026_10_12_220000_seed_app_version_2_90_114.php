<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Character Rating / attendance-sync / error-report release.
 *
 * xx = 89 (prior, from 2.89.108) + 1 new feature = 90.
 * yyy = 108 (prior) + 3 fixes + 3 improvements = 114.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.90.114')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.90.114',
            'date' => '2026-10-12',
            'remarks' => 'Class records now have a Character Rating tab for every quarter, subject teachers\' ratings feed the SCM packet automatically, attendance dates no longer appear on days a teacher has no class, and error reports now carry the details MIS needs to fix them',
            'changes' => json_encode([
                'features' => [
                    'Character Rating tab in every class record: each subject teacher rates every scholar on the seven CIM 4.6 character traits (E / VG / NI) for the quarter. The ratings are consolidated into the SCM packet\'s Character Rating document, the adviser sees which teachers have not finished and can remind them, and a quarter can no longer be submitted for approval until every teacher on the record has marked their rating complete',
                ],
                'fixes' => [
                    'Class record score cells no longer change when you scroll the page with the mouse wheel or trackpad over a selected score, and the up/down arrows were removed from the score boxes, so typed scores stay as entered',
                    'Attendance dates are no longer added to a class record on days the teacher has no class: only the teacher\'s own active, regular schedule counts, and cancelled or tentative slots, other teachers\' slots, other school years and ILP slots are ignored',
                    'The Executive Dashboard now reads IPCR figures from the current IPCR records instead of the retired version, and the class record header no longer shows "SY [object Object]" for the school year',
                ],
                'improvements' => [
                    'Class record print, PDF and Excel exports now show the full score and the category weight under the % and W% columns of each category, next to the total',
                    'The Unit Head view in Performance Management is now "My Unit" built on the current IPCR, the older IPCR menu entries are hidden from the sidebar, and the IPCR links on the Personal and Executive dashboards open the current IPCR pages',
                    'Reporting an error now asks you to describe what you were doing: "Report this" no longer pre-fills the description, a short sentence is required, and the error\'s status, code and reference are sent along automatically and shown to the MIS team',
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
        DB::table('app_versions')->where('version', '2.90.114')->delete();
        DB::table('app_versions')->where('version', '2.89.108')->update(['is_current' => true]);
    }
};
