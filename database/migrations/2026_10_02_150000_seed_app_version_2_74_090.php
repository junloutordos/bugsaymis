<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the SCM Documents release (also carries Discipline attachments, Document Tracking routing slips and
 * two print-layout improvements that were merged since 2.71.088).
 *
 * xx = 71 (prior, from 2.71.088) + 3 new features = 74.
 * yyy = 088 (prior) + 0 fixes + 2 improvements = 090.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.74.090')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.74.090',
            'date' => '2026-10-02',
            'remarks' => 'SCM Documents for the Scholarship Committee Meeting, plus discipline report attachments, Document Tracking routing slips and print layout improvements',
            'changes' => json_encode([
                'features' => [
                    'SCM Documents: generate, review, freeze and print the quarterly Scholarship Committee Meeting packets for each section — class profile, attendance, grading sheet, Director\'s List, low-grade and anecdotal reports and character rating — with PDF and Excel export and an adviser, checker and lock review flow',
                    'Discipline: attach photos and files to Anecdotal Reports, with lettered Annex captions that print in the report PDF',
                    'Document Tracking: external routing slips — the Office of the Campus Director issues the slip, Records can dispatch to several recipients, and the slip and its attachments print as one merged packet',
                ],
                'fixes' => [],
                'improvements' => [
                    'Activity Learning Plan: the DSA-24 and DSA-26 letters now follow the annotated QMS layout, with single-line gaps, justified text and a 400-character section limit with a live counter',
                    'Class Admission Slip: a more polished print layout with larger checkboxes and roomier spacing',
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
        DB::table('app_versions')->where('version', '2.74.090')->delete();
        DB::table('app_versions')->where('version', '2.71.088')->update(['is_current' => true]);
    }
};
