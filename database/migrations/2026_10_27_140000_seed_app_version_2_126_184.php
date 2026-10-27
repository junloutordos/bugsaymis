<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Calendar of Activities release (SWR-2026-0003) and the class record numbering fix.
 *
 * xx = 124 (prior, from 2.124.182) + 2 new features = 126.
 * yyy = 182 (prior) + 1 fix + 1 improvement = 184.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.126.184')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.126.184',
            'date' => '2026-10-27',
            'remarks' => 'The Calendar of Activities with proposal planning in Document Tracking, a calendar budget report, and class record rows numbered by position',
            'changes' => json_encode([
                'features' => [
                    'Calendar of Activities: everyone can see every programmed activity and competition with its dates (budgets stay private). When you file an Activity Proposal in Document Tracking, you first settle its title, budget and dates on the calendar; if a date is already taken, its owner is asked to move or keep it, and the calendar updates as soon as the proposal is filed',
                    'Calendar Budget Report: the Budget Officer and Planning Office can see the programmed, pending and released budget of each activity and competition, and export it to a spreadsheet',
                ],
                'fixes' => [
                    'Class Record: student rows are numbered by their position in the chosen sort (A-Z or Male/Female)',
                ],
                'improvements' => [
                    'Competitions & Winnings: a competition record can be linked to its Calendar of Activities entry so its programmed budget can be tracked',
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
        DB::table('app_versions')->where('version', '2.126.184')->delete();
        DB::table('app_versions')->where('version', '2.124.182')->update(['is_current' => true]);
    }
};
