<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Alternative Learning Program: formatted-text editor for QMS forms, complete printing, officer replace/remove.
 *
 * xx = 156 (prior, from 2.156.238) + 2 new features = 158.
 * yyy = 238 (prior) + 2 fixes + 1 improvement = 241.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.158.241')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.158.241',
            'date' => '2026-11-08',
            'remarks' => 'ALP forms get a text editor and print everything typed, and officers can be replaced or removed',
            'changes' => json_encode([
                'features' => [
                    'Alternative Learning Program: the long text boxes in the Application and Acceptance letters, the Constitution, the Risk Assessment Plan and the report assessments are now text editors. Authors can use bold, italic, underline, bulleted and numbered lists, and left or justified alignment, and the formatting appears in the printed QMS forms',
                    'Alternative Learning Program: on the Members & Officers tab, an officer can now be replaced by another member or removed. A replacement keeps the same position and needs a new Registrar certification, and both actions are recorded in the activity log',
                ],
                'fixes' => [
                    'Printing: the risk details typed for each planned activity (risk level, responsible person, emergency plan) now print in the Risk Assessment Plan, and the Period typed on a report now appears in its heading',
                    'Printing: paragraphs and line breaks typed in the ALP forms and the activity tables no longer run together on the printed form',
                ],
                'improvements' => [
                    'ALP QMS forms print with cleaner, consistent spacing between paragraphs and lists, and headings, table rows and signature blocks no longer split across pages',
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
        DB::table('app_versions')->where('version', '2.158.241')->delete();
        DB::table('app_versions')->where('version', '2.156.238')->update(['is_current' => true]);
    }
};
