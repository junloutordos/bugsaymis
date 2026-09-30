<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Meeting Recorder & Minutes release as a Preview (pilot) module.
 *
 * xx = 70 (prior, from 2.70.088) + 1 new feature = 71.
 * yyy = 088 (prior) + 0 fixes + 0 improvements = 088.
 *
 * The `preview` block is presentation-only (What's New modal, Changelog, release email): it is NOT a counted
 * bullet group, so it never affects the version number.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.71.088')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.71.088',
            'date' => '2026-09-30',
            'remarks' => 'Meeting Recorder (Preview): record a meeting from any page and get a speaker-labelled transcript and AI-drafted minutes, ready to print or export',
            'changes' => json_encode([
                'features' => [
                    'Meeting Recorder & Minutes (Preview): record a meeting with the REC button, review the transcript and AI-drafted minutes, approve them, then print a PDF or export to Word',
                ],
                'fixes' => [],
                'improvements' => [],
                'preview' => [
                    'label' => 'Preview',
                    'title' => 'Meeting Recorder & Minutes',
                    'note' => 'This module is in pilot testing. It may change, and results can contain mistakes, so please review the transcript and minutes before relying on them.',
                    'details' => [
                        'Start from the REC button on the right edge of any page, just below SOS, or open Meetings under Tools in the sidebar.',
                        'Choose your microphone, list the participants, and confirm that everyone knows the meeting is being recorded.',
                        'English, Filipino, or a mix of both is transcribed with speaker labels. You can rename speakers and click any line to replay it.',
                        'AI drafts the minutes, decisions and action items. You edit and approve them, then print a PDF or export to Word.',
                        'Only the organizer and the listed participants can view a meeting. Audio is deleted 90 days after approval (30 days if never approved); the transcript and minutes are kept.',
                        'Found a problem? Use Help > Report an error so MIS can fix it during the pilot.',
                    ],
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
        DB::table('app_versions')->where('version', '2.71.088')->delete();
        DB::table('app_versions')->where('version', '2.70.088')->update(['is_current' => true]);
    }
};
