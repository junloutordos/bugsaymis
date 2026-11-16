<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dyna answers about HR attendance and monitoring, academic data, the Weekly Assessment Tracker, leave and gate passes within each
 * person's role, finds employees by any form of their name, keeps student and personal details on screen only, and the Dyna Access
 * page and top bar are polished.
 *
 * xx = 176 (prior, from 2.176.289) + 5 new features = 181.
 * yyy = 289 (prior) + 5 features + 1 fix + 3 improvements = 298.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.181.298')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.181.298',
            'date' => '2026-11-16',
            'remarks' => 'Dyna can now answer about attendance monitoring, DTR, WFH, class records, faculty loads, the Weekly Assessment Tracker, leave and gate passes within your role, and finds people by any form of their name',
            'changes' => json_encode([
                'features' => [
                    'Ask Dyna about HR attendance: who is present, late, absent or on leave on a day, DTR summaries, WFH and online punch monitoring, for the campus, your division or yourself depending on your role',
                    'Ask Dyna about academic data: faculty load assignments, class records and their status, and student attendance, limited to the classes your role can see',
                    'Ask Dyna about the Weekly Assessment Tracker: plotting monitoring (who plots early or late), review status, and your own plotted and not-yet-plotted assessments',
                    'Ask Dyna about leave and gate passes: leave applications and credits of an employee, who is on leave on a day, and gate passes waiting for approval, within your role',
                    'Administrators and the Office of the Campus Director can ask Dyna to look up information in any part of Atlas, and Dyna shows which table and filters it used',
                ],
                'fixes' => [
                    'Dyna now finds an employee by any form of their name (any order, with or without middle name or title, nickname, email or number) and asks which one you mean when several match',
                ],
                'improvements' => [
                    'Students\' personal details and employees\' sensitive details are shown on your screen but never spoken aloud by Dyna',
                    'The Dyna Access page has a cleaner settings layout, and the top bar is refined with the Dyna button next to your account menu',
                    'The Office of the Campus Director now has campus-wide access to Dyna\'s HR and student lookups',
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
        DB::table('app_versions')->where('version', '2.181.298')->delete();
        DB::table('app_versions')->where('version', '2.176.289')->update(['is_current' => true]);
    }
};
