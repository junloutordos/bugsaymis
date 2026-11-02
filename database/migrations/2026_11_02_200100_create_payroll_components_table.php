<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** code, label, kind, group, calc, maps_to_item_column — in the accountant sheet's column order. */
    private const CATALOGUE = [
        ['BASIC',           'Salaries and Wages-Regular', 'earning',   'Compensation',   'salary',     'basic_salary'],
        ['PERA',            'PERA',                       'earning',   'Compensation',   'fixed',      'pera'],
        ['TARDINESS_LAWOP', 'Tardiness/LAWOP',            'deduction', 'Lates',          'lates_feed', 'lawop'],
        ['BIR',             'BIR Withholding Tax',        'deduction', 'Statutory',      'manual',     'bir_tax'],
        ['GSIS_RLIP',       'GSIS RLIP EE',               'deduction', 'Statutory',      'percent',    'gsis_contribution'],
        ['GSIS_POL',        'GSIS Pol. Loan',             'deduction', 'GSIS loans',     'loan',       'gsis_policy_loan'],
        ['GSIS_EMERGENCY',  'GSIS Emergency/Cal. Loan',   'deduction', 'GSIS loans',     'loan',       'gsis_emergency_loan'],
        ['GSIS_GFAL',       'GSIS GFAL',                  'deduction', 'GSIS loans',     'loan',       'gsis_gfal'],
        ['GSIS_CONSO',      'GSIS Conso Loan',            'deduction', 'GSIS loans',     'loan',       'gsis_consolidated_loan'],
        ['GSIS_EBIKE',      'GSIS E-bike Loan',           'deduction', 'GSIS loans',     'loan',       'gsis_ebike_loan'],
        ['GSIS_MPL',        'GSIS MPL',                   'deduction', 'GSIS loans',     'loan',       'gsis_mpl'],
        ['GSIS_CPL',        'GSIS CPL',                   'deduction', 'GSIS loans',     'loan',       'gsis_cpl'],
        ['GSIS_MPL_LITE',   'GSIS Multi-purpose Lite',    'deduction', 'GSIS loans',     'loan',       'gsis_mpl_lite'],
        ['PAGIBIG_EE',      'Pag-IBIG EE Share',          'deduction', 'Pag-IBIG',       'fixed',      'hdmf_contribution'],
        ['HDMF_MP2',        'Pag-IBIG MP2',               'deduction', 'Pag-IBIG',       'loan',       'hdmf_mp2'],
        ['HDMF_MPL',        'Pag-IBIG MPL',               'deduction', 'Pag-IBIG',       'loan',       'hdmf_salary_loan'],
        ['HDMF_CALAMITY',   'Pag-IBIG Calamity Loan',     'deduction', 'Pag-IBIG',       'loan',       'hdmf_calamity'],
        ['HDMF_SAFE',       'Pag-IBIG SAFE',              'deduction', 'Pag-IBIG',       'loan',       'hdmf_safe'],
        ['HDMF_HLF',        'Pag-IBIG HLF',               'deduction', 'Pag-IBIG',       'loan',       'hdmf_housing'],
        ['COOP',            'Pisay Caraga Employees Consumers Cooperative', 'deduction', 'Others', 'loan', 'credit_union'],
        ['LANDBANK',        'LANDBANK',                   'deduction', 'Others',         'loan',       'landbank_loan'],
        ['PHIC',            'PHIC EE Share',              'deduction', 'Statutory',      'percent',    'philhealth_contribution'],
        ['OTHER',           'Other Deductions',           'deduction', 'Others',         'manual',     'other_deductions'],
    ];

    public function up(): void
    {
        Schema::create('payroll_components', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('label');
            $table->string('kind', 12);           // earning | deduction
            $table->string('group', 40);
            $table->string('calc', 20);           // salary | fixed | percent | lates_feed | loan | manual
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('maps_to_item_column', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        foreach (self::CATALOGUE as $i => [$code, $label, $kind, $group, $calc, $map]) {
            DB::table('payroll_components')->insertOrIgnore([
                'code' => $code, 'label' => $label, 'kind' => $kind, 'group' => $group, 'calc' => $calc,
                'sort_order' => ($i + 1) * 10, 'maps_to_item_column' => $map, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_components');
    }
};
