<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Document Tracking approval steps, delegations and readable audit log release.
 *
 * xx = 126 (prior, from 2.126.184) + 3 new features = 129.
 * yyy = 184 (prior) + 3 fixes + 1 improvement = 188.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.129.188')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.129.188',
            'date' => '2026-10-27',
            'remarks' => 'Approval steps and co-proponents in Document Tracking, delegations in Access Control, a plain-language Audit Log, plus fixes for the meeting microphone, the role picker and Work Substitution Plans',
            'changes' => json_encode([
                'features' => [
                    'Document Tracking approval steps: a routing can now include approval steps (for example your Division Chief or a role holder) that approve or reject the document, linked to the Calendar of Activities. Activity proposals can also name co-proponents. Documents that are closed or awaiting approval can no longer be forwarded or edited past the approval',
                    'Delegations: an Administrator can let one person cover a teacher\'s Class Records, ILA, WAT or Homeroom Attendance work from Access Control, for an open-ended or dated period. The delegate stays logged in as themselves, signs with their own PIN, and signatures are marked "for <teacher>"',
                    'Audit Log in plain language: activity is shown as readable sentences grouped by day, with filters, a detail drawer showing what changed, and Excel/CSV export. Automatic system activity is hidden by default',
                ],
                'fixes' => [
                    'Meeting Recorder: the browser can now use the microphone once you allow it; a clear message tells you when the site settings are blocking it',
                    'Access Control: role cards in the role picker are no longer cut off at the edges',
                    'Work Substitution Plans: a draft plan\'s Edit and Sign & submit buttons now refresh when you return to an old tab, and My Plans has Edit and Open buttons on each draft or returned plan (ERR-2026-0178)',
                ],
                'improvements' => [
                    'Summary of Grading Sheet: shows the units row, marks science core and elective subjects, and spaces the signatories evenly',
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
        DB::table('app_versions')->where('version', '2.129.188')->delete();
        DB::table('app_versions')->where('version', '2.126.184')->update(['is_current' => true]);
    }
};
