<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Payroll Workbench, balanced Employee Functions weights, and Payroll help guides.
 *
 * xx = 146 (prior, from 2.146.215) + 2 new features = 148.
 * yyy = 215 (prior) + 2 fixes + 2 improvements = 219.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.148.219')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.148.219',
            'date' => '2026-11-02',
            'remarks' => 'A new Payroll Workbench, balanced Employee Functions weights, and step-by-step Payroll guides',
            'changes' => json_encode([
                'features' => [
                    'Payroll Workbench: Accounting can now prepare, check and certify the monthly payroll in Atlas, record loans and deductions, sign with a PIN, and release payslips. Payroll in Atlas starts with November 2026',
                    'Employee Functions: Core and Support weights now balance automatically so each group adds up to 100%',
                ],
                'fixes' => [
                    'Employee Functions: adding, editing or deleting a function now updates right away without reloading the page',
                    'Performance targets: Core and Support item weights now stay at 100 when functions are added or removed during the period',
                ],
                'improvements' => [
                    'My Payslips now lists your loans and recurring deductions with the monthly amount and the balance',
                    'Help Center: new Payroll guides with step-by-step page tours, and tour buttons now use the Atlas blue',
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
        DB::table('app_versions')->where('version', '2.148.219')->delete();
        DB::table('app_versions')->where('version', '2.146.215')->update(['is_current' => true]);
    }
};
