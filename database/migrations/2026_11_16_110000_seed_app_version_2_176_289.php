<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dyna reads and acts across many more Atlas modules within each person's role, shows spoken-answer details on screen,
 * plus general bug and error fixes.
 *
 * xx = 173 (prior, from 2.173.283) + 3 new features = 176.
 * yyy = 283 (prior) + 3 features + 2 fixes + 1 improvement = 289.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.176.289')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.176.289',
            'date' => '2026-11-16',
            'remarks' => 'Dyna can now look things up across most Atlas modules and act on software requests and error reports, always within your role, and bug fixes across Atlas',
            'changes' => json_encode([
                'features' => [
                    'Ask Dyna about software requests, error reports and Document Tracking: look up your own or, if you are a reviewer, the queue, and file a software request, add a comment or update a status, always after you confirm',
                    'Ask Dyna about your own records in many more modules, such as work-from-home attendance, schedules, HR document requests, learning and development, accomplishments, activity management and more, plus your payslips and the status of your SALN',
                    'Dyna now follows your role everywhere: the Administrator and OCD see the whole campus, Division Chiefs and the CID Chief see their division, and everyone else sees their own records. Dyna says which one it is showing',
                ],
                'fixes' => [
                    'When you talk to Dyna, tables, steps and reports now appear on screen, and Dyna only says details are on your screen when there are any',
                    'Bug and error fixes across Atlas to keep it running reliably',
                ],
                'improvements' => [
                    'Division Chiefs and the CID Chief can now ask Dyna about headcount, leave, faculty load, class records and teacher attendance for their division',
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
        DB::table('app_versions')->where('version', '2.176.289')->delete();
        DB::table('app_versions')->where('version', '2.173.283')->update(['is_current' => true]);
    }
};
