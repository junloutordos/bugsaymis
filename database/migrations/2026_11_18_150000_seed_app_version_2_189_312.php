<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Activity and Flag Ceremony attendance now feed Class Admission Slips and the Daily Attendance screens,
 * announcements can be emailed with delivery tracking, and Teacher Evaluation gains late windows and comment annexes.
 *
 * xx = 185 (prior, from 2.185.304) + 4 new features = 189.
 * yyy = 304 (prior) + 4 features + 2 fixes + 2 improvements = 312.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.189.312')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.189.312',
            'date' => '2026-11-18',
            'remarks' => 'Absences from school activities now need a Class Admission Slip just like Flag Ceremony absences, and advisers see Flag and Activity attendance beside the daily attendance. Announcements can be emailed to their audience with a delivery report, and the Teacher Evaluation reports have a cleaner, consistent look with the students\' comments included.',
            'changes' => json_encode([
                'features' => [
                    'Activity attendance and Class Admission Slips: a student who was on an activity but missed a session now appears in the Registrar\'s slip queue, a same-day whole-day absence slip covers it, and an issued slip locks that record. Daily Attendance and the Student Whereabouts board show Flag Ceremony, Flag Retreat and Activity absences, and the monthly report lists them for information',
                    'Log an activity from an AMS activity: pick the AMS activity (or a class schedule adjustment) when logging activity attendance and the title and each student\'s attendance are filled in for you',
                    'Announcements by email: publishing an announcement can email its audience (staff, students and parents who accept email), with a details page showing who received it, who did not and why, and buttons to resend',
                    'Teacher Evaluation: CID can allow one student a short late window to finish a missed evaluation after results are finalized, and the consolidated report (PDF, Excel and the HR filing packet) can include every student\'s anonymous comments',
                ],
                'fixes' => [
                    'Two-step sign-in now asks "Trust this browser?" on its own screen after the code is entered',
                    'The Character Rating cell dialog only lists the teachers who actually teach the scholar, and tells you how many teachers are still rating',
                ],
                'improvements' => [
                    'Teacher Evaluation PDFs use one consistent typeface and fixed column widths, so reports are no longer stretched or mixed in font',
                    'Atlas Watchtower can filter the two-step sign-in list by status (not yet, set up, exempt, everyone)',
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
        DB::table('app_versions')->where('version', '2.189.312')->delete();
        DB::table('app_versions')->where('version', '2.185.304')->update(['is_current' => true]);
    }
};
