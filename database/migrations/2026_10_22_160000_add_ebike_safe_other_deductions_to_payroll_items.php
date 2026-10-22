<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->decimal('gsis_ebike_loan', 14, 2)->default(0)->after('gsis_mpl_lite');
            $table->decimal('hdmf_safe', 14, 2)->default(0)->after('hdmf_mp2');
            $table->decimal('other_deductions', 14, 2)->default(0)->after('credit_union');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->dropColumn(['gsis_ebike_loan', 'hdmf_safe', 'other_deductions']);
        });
    }
};
