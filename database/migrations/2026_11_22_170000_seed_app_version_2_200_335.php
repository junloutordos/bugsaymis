<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Datatables for the Software Request queue and Error Reports, plus a link-safety fix.
 *
 * xx = 200 (prior, from 2.200.332) + 0 new features = 200.
 * yyy = 332 (prior) + 0 features + 1 fix + 2 improvements = 335.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.200.335')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.200.335',
            'date' => '2026-11-22',
            'remarks' => 'The Software Request queue and Error Reports are now searchable, filterable tables that can be exported and printed.',
            'changes' => json_encode([
                'features' => [],
                'fixes' => [
                    'Error Reports: the page link on a report is only clickable when it is a normal web address',
                ],
                'improvements' => [
                    'Software Request queue: now a table with search, filters for type, urgency, status, effort, risk, division and dates, sortable columns, an All tab, and CSV, Excel and print of what you are looking at',
                    'Error Reports: now a table with search, filters for status, priority, evidence, assignee, classification and dates, sortable columns, and CSV, Excel and print of the filtered list',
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
        DB::table('app_versions')->where('version', '2.200.335')->delete();
        DB::table('app_versions')->where('version', '2.200.332')->update(['is_current' => true]);
    }
};
