<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SWR-2026-0080: set when the row covers an ALP session instead of a scheduled class.
        Schema::table('work_substitution_plan_periods', function (Blueprint $table) {
            $table->unsignedBigInteger('alp_program_cycle_id')->nullable()->after('class_schedule_id');
            $table->index(['alp_program_cycle_id', 'date'], 'wsp_period_alp_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('work_substitution_plan_periods', function (Blueprint $table) {
            $table->dropIndex('wsp_period_alp_date_index');
            $table->dropColumn('alp_program_cycle_id');
        });
    }
};
