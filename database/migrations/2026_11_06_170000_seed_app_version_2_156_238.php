<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * OCD gate pass review details, Official Time rename, leave attachment upload fix, one-page printing.
 *
 * xx = 155 (prior, from 2.155.234) + 1 new feature = 156.
 * yyy = 234 (prior) + 3 fixes + 1 improvement = 238.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.156.238')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.156.238',
            'date' => '2026-11-06',
            'remarks' => 'Gate pass review shows the date and details, leave attachments upload again, and forms print on one page',
            'changes' => json_encode([
                'features' => [
                    'Gate Pass review: the OCD now sees the gate pass date, time, type, destination, purpose, the employee and division, when it was filed and when the Division Chief approved it, with the approval route, in the Approvals Inbox, the OCD Approval page, the Gate Pass page and the emails. The OCD Approval page is redesigned with counts for waiting, today, upcoming and date-passed requests. The emailed approve link now opens a review page and approves only when you press Approve, and a decline now requires and saves its reason',
                ],
                'fixes' => [
                    'Attachments: attaching a Supporting Document to a leave application, or uploading a document to an employee 201 file, no longer fails with "Forbidden". Files are now stored securely, and leave documents can be opened from the leave page by the employee, HR and the approvers',
                    'Gate Pass: the type "Office Time" is now called "Official Time", as on the printed form',
                    'Printing: the gate pass and the leave application now print on exactly one A4 page',
                ],
                'improvements' => [
                    'Messages that used to pop up as plain browser alerts and prompts now use the same dialogs as the rest of the system',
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
        DB::table('app_versions')->where('version', '2.156.238')->delete();
        DB::table('app_versions')->where('version', '2.155.234')->update(['is_current' => true]);
    }
};
