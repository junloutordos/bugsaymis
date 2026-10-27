<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the WAT reschedule, Student Whereabouts board and notification preferences release, plus the
 * ERR-2026-0179 Science fix.
 *
 * xx = 130 (prior, from 2.130.189) + 3 new features = 133.
 * yyy = 189 (prior) + 3 features + 1 fix = 193.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.133.193')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.133.193',
            'date' => '2026-10-27',
            'remarks' => 'Teachers can reschedule plotted assessments for the coordinator\'s approval, advisers get a Student Whereabouts board, and everyone can choose how they are notified',
            'changes' => json_encode([
                'features' => [
                    'Weekly Assessment Tracker: a subject teacher can ask to move a plotted assessment to a later date, from My WAT Tracker or the class record Setup tab. The date changes only after the Homeroom Coordinator accepts. Students are told right away that the move is pending approval and again once it is confirmed. When the week was already signed, the coordinator generates an updated WAT (Revision) that goes through the ACIDAA and the CID Chief again, with the changes listed for the approvers. Coordinators and teachers are reminded about requests that keep waiting',
                    'Homeroom Attendance: Student Whereabouts board for advisers showing each student\'s gate arrival and departure, whole-day status, every subject period, clinic, Guidance and admission slips, with students who are present at homeroom but absent or cut in a period flagged, plus an end-of-day summary notification at 4:45 PM on weekdays',
                    'Profile: Notification preferences. Choose in-app and email notifications per category, and pause notifications with Do Not Disturb (manual or quiet hours). Security and emergency notices are always delivered',
                ],
                'fixes' => [
                    'Science Core: Fill empty cells with VG now also fills blank teacher columns, and applying it with nothing selected no longer shows an error',
                ],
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
        DB::table('app_versions')->where('version', '2.133.193')->delete();
        DB::table('app_versions')->where('version', '2.130.189')->update(['is_current' => true]);
    }
};
