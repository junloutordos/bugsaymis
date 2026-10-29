<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Plotting Monitoring report, office-email dispatch, and same-day WAT plotting release.
 *
 * xx = 134 (prior, from 2.134.197) + 2 new features = 136.
 * yyy = 197 (prior) + 1 fix + 3 improvements = 201.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.136.201')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.136.201',
            'date' => '2026-10-29',
            'remarks' => 'Plotting Monitoring report, documents can be emailed to offices, and the same Weekly Assessment Tracker plot now covers all of a teacher\'s sections',
            'changes' => json_encode([
                'features' => [
                    'Weekly Assessment Tracker: new Plotting Monitoring report for Homeroom Coordinators and the ACIDAA showing when each teacher plotted against the Wednesday 12 NN deadline (Advance, On time or Late), whether every section they teach was plotted, and each teacher\'s habit over a week, month, semester or the school year, with PDF and Excel downloads',
                    'Document Tracking: documents dispatched to offices can now be emailed to them directly, with the subject taken from the routing slip as "FOR ACTION - subject". The OCD can also replace the routing slip scan if the wrong one was uploaded',
                ],
                'fixes' => [
                    'Weekly Assessment Tracker: "Apply to sections" now copies the Setup to every other section the teacher handles for the subject, or to none at all, and names each section that blocked it instead of leaving some sections copied and others not',
                ],
                'improvements' => [
                    'Weekly Assessment Tracker: an assessment plotted for a teacher\'s subject now lands on the same day in every section the teacher handles, and later edits and deletes follow all of them. A week whose sections differ can no longer be signed by the Homeroom Coordinator (from the week of 2 November)',
                    'Search boxes on list pages that search the server now search when you press Enter or the Search button instead of on every keystroke',
                    'Delete, remove, cancel, release and submit buttons now ask you to confirm first, naming the record, so a stray click no longer changes anything',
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
        DB::table('app_versions')->where('version', '2.136.201')->delete();
        DB::table('app_versions')->where('version', '2.134.197')->update(['is_current' => true]);
    }
};
