<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the class record CSV export / GSU QMS-form PDFs / WAT review deadlines release.
 *
 * xx = 91 (prior, from 2.91.116) + 3 new features = 94.
 * yyy = 116 (prior) + 5 fixes + 4 improvements = 125.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.94.125')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.94.125',
            'date' => '2026-10-19',
            'remarks' => 'Class records can now be exported as a CSV for the PSHS system, GSU requests print as the official QMS forms, and the weekly assessment tracker review deadlines are now enforced, alongside fixes to class record printing, sign-off and section transfers',
            'changes' => json_encode([
                'features' => [
                    'Class record CSV export: once a quarter has been approved, download that quarter\'s grades as a CSV (student number, name, grade and the remarks columns) ready to upload to the PSHS system',
                    'GSU requests now print as the official QMS forms: Work Request, Vehicle Request, Facility Request, Service Request and the Pre-Repair Inspection are generated as PDFs laid out exactly like their paper forms',
                    'Weekly assessment tracker review deadlines are now enforced: the Coordinator reviews by Thursday 5:00 PM and the ACIDAA by Friday 12:00 NN, and only an Administrator can act after the deadline',
                ],
                'fixes' => [
                    'Class record PDF: the Adjectival Equivalent column no longer stretches across the page on records with few assessments, and now sizes itself to the longest rating',
                    'Class record PDF: group headers now print the full category name instead of its short code',
                    'Class records: when a score cannot be saved, the grid now shows the reason the server gave instead of a generic error',
                    'Class record approval: the approve and co-sign PIN windows no longer wrongly say that no signature image is set when one exists',
                    'Section transfers: a student moved to another section is now removed from the old section\'s class records instead of appearing on both sections\' records',
                ],
                'improvements' => [
                    'Class record and ILA PDFs are now fitted onto a single page, so the signatories and footer always print together with the grades',
                    'Shared PEHM class records now print every co-teacher as a signatory, and each co-teacher can sign with their own PIN',
                    'New AdTech 1 and 2 grading option that labels the main category Summative Assessments',
                    'Digital signature labels now sit on one row with the signature image',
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
        DB::table('app_versions')->where('version', '2.94.125')->delete();
        DB::table('app_versions')->where('version', '2.91.116')->update(['is_current' => true]);
    }
};
