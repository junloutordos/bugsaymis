<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ALP adviser evaluation, on-screen ALP report forms, Privacy & Terms, and tighter privacy protection.
 *
 * xx = 233 (prior, from 2.233.410) + 3 new features = 236.
 * yyy = 410 (prior) + 3 features + 2 fixes + 2 improvements = 417.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.236.417')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.236.417',
            'date' => '2026-12-11',
            'remarks' => 'ALP adviser evaluation, on-screen ALP report forms, Privacy & Terms, and tighter privacy protection.',
            'changes' => json_encode([
                'features' => [
                    'ALP Adviser Evaluation: club members rate their adviser anonymously in the Student Portal. The ALP Coordinator reviews the comments and releases each adviser their own result, with PDF and Excel summaries. A member\'s club adviser clearance item is held until they submit',
                    'ALP report forms: the Accomplishment and Attendance Summary reports are now filled in on screen, with activities and attendance already listed. Submitting also signs the report as ALP Adviser',
                    'Privacy & Terms: the Privacy Officer can prepare and publish the Atlas Privacy Notice, Terms of Use and optional consents, and see who has accepted them. You are not asked anything until they are published',
                ],
                'fixes' => [
                    'ALP reports: Save draft and Submit report now work after you pick a report type',
                    'Student Portal on phones: the tab bar is back at the bottom of the screen',
                ],
                'improvements' => [
                    'Tighter privacy: student profile pages and ID cards open only for the Registrar and Administrators; work-from-home, online punch and face enrolment photos open only for their owner and those who monitor them; and the assistant is no longer given students\' health, guidance or discipline records',
                    'Database backups are now encrypted, and old copies are removed as scheduled',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'ALP Adviser Evaluation',
                    'body' => 'Club members rate their adviser anonymously. The ALP Coordinator reviews the comments, then releases each adviser their own result. (Sample data shown.)',
                    'image' => 'whats-new/2.236.417/alp-adviser-evaluation.webp',
                    'alt' => 'Adviser evaluation results by club with ratings out of five, using sample names',
                ],
                [
                    'type' => 'image',
                    'title' => 'ALP reports, filled in on screen',
                    'body' => 'Your activities are already listed. Choose a remark for each, write the assessment, then submit and sign in one step. (Sample data shown.)',
                    'image' => 'whats-new/2.236.417/alp-report-forms.webp',
                    'alt' => 'Accomplishment report form listing activities with a remark choice for each',
                ],
                [
                    'type' => 'image',
                    'title' => 'Privacy & Terms',
                    'body' => 'Fill in the blanks, then publish. You can change the required date or withdraw a document afterwards, and see who has agreed.',
                    'image' => 'whats-new/2.236.417/privacy-and-terms.webp',
                    'alt' => 'Privacy and Terms page listing the four documents and their status',
                    'permission' => 'policies.manage',
                    'route' => 'admin.policies.index',
                    'cta' => 'Open Privacy & Terms',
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
        DB::table('app_versions')->where('version', '2.236.417')->delete();
        DB::table('app_versions')->where('version', '2.233.410')->update(['is_current' => true]);
    }
};
