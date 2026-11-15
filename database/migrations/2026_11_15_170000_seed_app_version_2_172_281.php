<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dyna gets clearer answers with step-by-step guides, tables and flow diagrams, answers about your own data,
 * a finder for reports, and a calm female voice you can change.
 *
 * xx = 168 (prior, from 2.168.273) + 4 new features = 172.
 * yyy = 273 (prior) + 4 features + 2 fixes + 2 improvements = 281.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.172.281')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.172.281',
            'date' => '2026-11-15',
            'remarks' => 'Dyna now answers with step-by-step guides, tables and flow diagrams, knows your own leave, DTR, approvals and requests, finds reports for you, and speaks in a calm female voice you can change',
            'changes' => json_encode([
                'features' => [
                    'Dyna shows how-to answers as numbered step-by-step guides with the exact buttons to press, and approval routes as flow diagrams, instead of a block of text',
                    'Ask Dyna about your own information: leave credits and applications, DTR status, items waiting for your approval, your requests and your IPCR status, shown as tables you can copy or download',
                    'Ask Dyna to find a report, export, print or PDF and it opens the page you are allowed to use, with the download options',
                    'Choose Dyna\'s voice: a calm female voice is now the default, and you can pick another from the voice screen. Administrators can set the default voice for everyone or for one person under Dyna Access',
                ],
                'fixes' => [
                    'Dyna\'s spoken answers are no longer cut off partway, including on phones',
                    'Dyna no longer fails to answer some questions with an error',
                ],
                'improvements' => [
                    'Dyna\'s answers lead with the answer, name the exact page and button, and state the period and totals for any figures',
                    'Dyna now searches the whole Atlas help library for a question, even when it is worded loosely',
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
        DB::table('app_versions')->where('version', '2.172.281')->delete();
        DB::table('app_versions')->where('version', '2.168.273')->update(['is_current' => true]);
    }
};
