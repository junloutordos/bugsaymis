<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Half-day holidays, work suspensions per employee category, and Employee Functions refinements.
 *
 * xx = 148 (prior, from 2.148.219) + 2 new features = 150.
 * yyy = 219 (prior) + 2 fixes + 3 improvements = 224.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.150.224')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.150.224',
            'date' => '2026-11-03',
            'remarks' => 'Half-day holidays, work suspensions for a specific employee category, and Employee Functions refinements',
            'changes' => json_encode([
                'features' => [
                    'Holidays: a holiday can now cover only the morning, only the afternoon, or a custom time range, and a new Work Suspension type is available. Late, undertime and hours in the DTR are measured against the shortened day, and leave without pay is charged for the remaining part of the day',
                    'Work Suspension: a suspension can apply to all employees or to one category (Plantilla Teaching, Plantilla Non-Teaching, COS Teaching or COS Non Teaching) and shows in the DTR of those employees only. A suspension that includes teachers is recorded in the Academic Calendar automatically as a class suspension',
                ],
                'fixes' => [
                    'DTR: holidays marked "Recurring annually" now apply to the DTR in later years',
                    'Employee Functions: editing a function synced from Faculty Loading no longer creates a duplicate row or re-splits the weights, and a Fixed weight is kept',
                ],
                'improvements' => [
                    'Holidays: adding, changing or removing a holiday now refreshes the existing DTR records of the affected employees automatically, and the DTR print marks partial-day holidays',
                    'Employee Functions: the Functions catalogue can now include Support entries for Teaching staff, and Academic Unit Heads can apply them within their own unit',
                    'IPCR V2 print: the Comments and Recommendations for Development Purposes always prints, and a Print PDF button is available on the Division Chief, HR and PMT pages',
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
        DB::table('app_versions')->where('version', '2.150.224')->delete();
        DB::table('app_versions')->where('version', '2.148.219')->update(['is_current' => true]);
    }
};
