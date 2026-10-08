<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Report Center release (also itemises the rebuilt Help Center, AtlasGo admission-slip requests,
 * class record digital sign-off, Meeting Minutes v2 and Certificate of Appearance requests merged since 2.74.090).
 *
 * xx = 74 (prior, from 2.74.090) + 6 new features = 80.
 * yyy = 090 (prior) + 2 fixes + 4 improvements = 096.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.80.096')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.80.096',
            'date' => '2026-10-05',
            'remarks' => 'Report Center, a rebuilt Help Center, AtlasGo admission-slip requests, class record digital sign-off and Meeting Minutes v2',
            'changes' => json_encode([
                'features' => [
                    'Report Center: a searchable catalog of 14 HR, attendance, leave and payroll reports with filters, charts and PDF, Excel and CSV export, scoped to each viewer\'s division',
                    'Help Center: rebuilt as role-aware guides for every module, with search and an on-this-page outline',
                    'AtlasGo: students request Class Admission Slips from the app, and the Registrar reviews, approves or rejects them from a new Student Requests tab, with push reminders',
                    'Class Records: AUH and CID Chief digital sign-off stages, a Print button, and a template footer with signatures and legend on the PDF and Excel export',
                    'Meeting Minutes: detailed multi-pass minutes with key points, concerns and resolutions, a Bisaya-mixed language mode, transcript cleanup and speaker-name suggestions',
                    'Certificate of Appearance: employees request certificates for visitors and the Office of the Campus Director approves them through the Approvals inbox',
                ],
                'fixes' => [
                    'Class Records: final grades are now truncated to two decimals per STA-9',
                    'AtlasGo: push notifications now reach students who sign in with Google',
                ],
                'improvements' => [
                    'Developer page: redesigned to match the new sign-in screen',
                    'Help menu: a new QMS Manuals submenu linking to the Campus and PSHS System folders',
                    'Class Records: the quarter PDF now carries the WAT letterhead, a clearer title with school year and quarter, and more signature space',
                    'Activity Learning Plan: every ILA date now defaults to Compliant, including manually entered dates',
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
        DB::table('app_versions')->where('version', '2.80.096')->delete();
        DB::table('app_versions')->where('version', '2.74.090')->update(['is_current' => true]);
    }
};
