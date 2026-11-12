<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Document Tracking: newest-first lists and email delivery status with resend; Request for Services: division chiefs go
 * straight to FAD; plus attendance, schedule, error-report and email fixes.
 *
 * xx = 158 (prior, from 2.158.241) + 3 new features = 161.
 * yyy = 241 (prior) + 8 fixes + 1 improvement = 250.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.161.250')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.161.250',
            'date' => '2026-11-12',
            'remarks' => 'Document Tracking shows the newest documents first and tells Records whether dispatch emails were delivered, and emails no longer fail at random',
            'changes' => json_encode([
                'features' => [
                    'Request for Services: when a Division Chief files a request, it now goes straight to the FAD Chief for approval instead of waiting for another approver',
                    'Document Tracking: document lists now show the newest documents first, with a switch to show the oldest first',
                    'Document Tracking: Records and document administrators can now see whether the email for each recipient or office was delivered, and resend any that failed. The unit head is also notified when a document is dispatched to their unit',
                ],
                'fixes' => [
                    'Messengerial Requests: the OCD approver now sees the requests assigned to them in the Approvals Inbox and can open the For Approval page',
                    'Homeroom Attendance: a covering teacher\'s attendance now counts when the scheduled teacher is on approved travel or leave',
                    'Homeroom Attendance: the monthly attendance report PDF now names the assigned adviser and coordinator',
                    'Homeroom Attendance: an elective or Science Core class that had an old duplicate record is now listed once in the Subject Attendance Monitor, with its meetings counted correctly',
                    'Faculty Loading: when a class load is transferred or swapped, every schedule block of that class now moves to the new teacher, so it shows on their schedule',
                    'Weekly Assessment Tracker: Science Core and elective plots are now checked against their students\' homeroom budget',
                    'Error Reports: a report about a failed save or delete is no longer answered automatically with generic advice, and the notification now opens the report on its own tab',
                    'Emails: notification emails no longer fail from time to time with a connection timeout',
                ],
                'improvements' => [
                    'Class Records: when a date cannot be removed because absences on it were excused through admission slips, the message now explains why and what to do',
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
        DB::table('app_versions')->where('version', '2.161.250')->delete();
        DB::table('app_versions')->where('version', '2.158.241')->update(['is_current' => true]);
    }
};
