<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fixes 2026_09_27_090000_backfill_pre_launch_app_versions: that migration
 * ran clean on production (logged DONE) but the 15 rows never appeared on
 * the public changelog. Root cause — its "insert if not already present"
 * guard silently no-op'd because production already had these exact rows
 * from the OLD pure-manual bump-version.sh system (they were real historical
 * releases, not dev-only fixtures) — hidden (is_visible=false), same as
 * dev's copy. The migration only knew how to insert, never how to flip
 * visibility on an existing row.
 *
 * This does the actual fix: flip is_visible=true on whichever of these rows
 * already exist, and insert any that genuinely don't (covers a fresh
 * environment that has neither).
 */
return new class extends Migration
{
    private array $versions = [
        '1.0.1', '1.1.0', '1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.5.1',
        '1.6.0', '1.7.0', '1.7.1', '1.7.2', '1.7.3', '1.7.4', '1.7.5', '1.8.0',
    ];

    public function up(): void
    {
        DB::table('app_versions')
            ->whereIn('version', $this->versions)
            ->update(['is_visible' => true, 'updated_at' => now()]);

        // Fallback for an environment that never had these rows at all
        // (e.g. a fresh DB, unlike production's pre-existing history).
        $rows = [
            ['1.0.1', '2026-07-14', '3 fixes', [], [
                'Atlas Sentinel reformat + re-enroll no longer forks a duplicate equipment record',
                'Stop 403s on sidebar links whose route inherited the wrong permission',
                'Break same-day version-history ties by id, newest first',
            ], []],
            ['1.1.0', '2026-07-14', '4 new features, 1 fix', [
                'Group By Faculty calendar view by Division/Office',
                'Add fixed Friday Flag Retreat Ceremony block to schedule generation',
                'Polish class-schedule generation (homeroom, ALP, same-day, calendar breaks)',
                'Add Independent Learning Period (ILP) to subjects and class scheduling',
            ], ['Correct PMS history class casing causing 500 on merge'], []],
            ['1.2.0', '2026-07-15', '1 new feature, 1 fix', [
                'Add bulk Reassign TBA panel to Load Assignments',
            ], ['Prevent 500 on auto-assign apply when teaching slot already taken'], []],
            ['1.3.0', '2026-07-15', '1 new feature', [
                'Add per-assignment reassign action (faculty to faculty)',
            ], [], []],
            ['1.4.0', '2026-07-15', '2 new features, 1 improvement', [
                'Add section assessment calendar + hard-enforce 3/day cap',
                'HR-wide PDS status view + annual update tracking',
            ], [], [
                'Harmonize Faculty Loading and Performance Management roster/ratings',
            ]],
            ['1.5.0', '2026-07-15', '2 new features', [
                'Add sidebar link to HR-wide PDS Records view',
                'Bulk resend + show resend icon on pending emails',
            ], [], []],
            ['1.5.1', '2026-07-15', '1 fix', [], [
                'Dynamic event font sizing + Wed/Fri blocked-slot overlap',
            ], []],
            ['1.6.0', '2026-07-15', '2 new features, 1 improvement', [
                'Read-only Weekly Schedule card on Section Show',
                'Merge unplaced-subjects tray into per-group calendar headers',
            ], [], [
                'Extract shared ScheduleCalendarCard with full-screen + print',
            ]],
            ['1.7.0', '2026-07-16', '3 new features', [
                'Weekly Assessment Tracker (WAT)',
                'Add official schedule printing',
                'Auto-place remaining unplaced subjects + per-chip slot suggestions',
            ], [], []],
            ['1.7.1', '2026-07-16', '1 fix', [], [
                'Guard print URL against null-section/faculty groups',
            ], []],
            ['1.7.2', '2026-07-16', '1 fix, 1 improvement', [], [
                'Hide null-keyed group cards on Schedules page',
            ], [
                'Derive WAT assessment type from grading category',
            ]],
            ['1.7.3', '2026-07-16', '2 fixes', [], [
                'Restore Grade 8 schedule capacity',
                'Stop overload warning on schedule moves',
            ], []],
            ['1.7.4', '2026-07-16', '1 fix', [], [
                'Respect committed schedules in AI generation',
            ], []],
            ['1.7.5', '2026-07-16', '1 fix', [], [
                'Remove afternoon breaks and extend Grade 8',
            ], []],
            ['1.8.0', '2026-07-16', '2 new features', [
                'Restrict assessment dates to scheduled class days',
                'Official CID print layouts + 3-line calendar cells',
            ], [], []],
        ];

        foreach ($rows as [$version, $date, $remarks, $features, $fixes, $improvements]) {
            if (DB::table('app_versions')->where('version', $version)->exists()) {
                continue;
            }

            DB::table('app_versions')->insert([
                'version' => $version,
                'date' => $date,
                'remarks' => $remarks,
                'changes' => json_encode([
                    'features' => $features,
                    'fixes' => $fixes,
                    'improvements' => $improvements,
                ]),
                'is_current' => false,
                'is_visible' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('app_versions')
            ->whereIn('version', $this->versions)
            ->update(['is_visible' => false]);
    }
};
