<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * My Signature Activity gets a page guide, a "How digital signing works" explainer and PDF/Excel/CSV exports;
 * the ILA Monitoring Report shows the date each person signed (SWR-2026-0076).
 *
 * xx = 227 (prior, from 2.227.396) + 1 new feature = 228.
 * yyy = 396 (prior) + 1 feature + 1 fix + 1 improvement = 399.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.228.399')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.228.399',
            'date' => '2026-12-09',
            'remarks' => 'Clearer, exportable Signature Activity, and signing dates on the ILA Monitoring Report.',
            'changes' => json_encode([
                'features' => [
                    'My Signature Activity now explains itself: a short guide to reading the page, and a "How digital signing works" button that shows how your signature is created, checked and protected. Export your activity as a PDF report, an Excel workbook or a CSV file',
                ],
                'fixes' => [
                    'Administrators no longer receive an email each time an ILA Monitoring Report is submitted, unless they are the person it is waiting on',
                ],
                'improvements' => [
                    'The ILA Monitoring Report now shows the date each person signed, under their signature',
                ],
            ]),
            'highlights' => null,
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.228.399')->delete();
        DB::table('app_versions')->where('version', '2.227.396')->update(['is_current' => true]);
    }
};
