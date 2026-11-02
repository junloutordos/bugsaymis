<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_period_lines', function (Blueprint $table) {
            $table->unsignedSmallInteger('days_override')->nullable()->after('days_in_month');
        });
        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->json('excluded_user_ids')->nullable()->after('totals_json');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_period_lines', fn (Blueprint $t) => $t->dropColumn('days_override'));
        Schema::table('payroll_periods', fn (Blueprint $t) => $t->dropColumn('excluded_user_ids'));
    }
};
