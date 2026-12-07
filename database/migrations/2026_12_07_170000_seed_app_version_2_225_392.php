<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ALP reports, study leave, ILA Monitoring Report, housekeeping checklist, AMS attendance sync,
 * leave and DTR punch review, rest-day DTR, and screenshots in What's New.
 *
 * xx = 218 (prior, from 2.218.383) + 7 new features = 225.
 * yyy = 383 (prior) + 7 features + 0 fixes + 2 improvements = 392.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.225.392')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.225.392',
            'date' => '2026-12-07',
            'remarks' => 'Eight new ALP reports, Study Leave tracking, the ILA Monitoring Report, an online Good Housekeeping Checklist, and screenshots in What\'s New.',
            'changes' => json_encode([
                'features' => [
                    'ALP Reports: eight all-clubs reports (Terminal, Accreditation Documents, Attendance Infractions, Certificates of Completion, Financials and more), each with PDF and Excel export',
                    'Study Leave: HR can record Full-time and Partial Study Leave from the List of Employees, and your DTR shows it correctly with no late or undertime',
                    'ILA Monitoring Report: subject teachers submit and sign it in Atlas, then it moves through the Homeroom Coordinator, ACIDAA and CID Chief in the Approvals Inbox',
                    'Good Housekeeping Checklist: Dorm Assistants score each room online and the SSD Chief signs off the day, with a weekly summary and a printable form',
                    'Leave and DTR review: HR now gets a list of approved leave days that have DTR punches, and can cancel those days or confirm the leave stands',
                    'Class Admission Slips: students marked absent in AMS now show up for their Homeroom activity, so they can request a slip',
                    'What\'s New now shows screenshots of new features, with a Show me button that takes you straight to them',
                ],
                'fixes' => [],
                'improvements' => [
                    'DTR now shows work done on rest days and holidays; COS employees get overtime and Plantilla Teaching can claim a service credit',
                    'Software Requests: the manage queue now lists the newest request first',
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
        DB::table('app_versions')->where('version', '2.225.392')->delete();
        DB::table('app_versions')->where('version', '2.218.383')->update(['is_current' => true]);
    }
};
