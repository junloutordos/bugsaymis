<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_tap_logs', function (Blueprint $table) {
            // Set when the tap covered another teacher's class under an approved Work Substitution Plan.
            $table->unsignedBigInteger('work_substitution_period_id')->nullable()->after('class_schedule_day_adjustment_id');
        });
    }

    public function down(): void
    {
        Schema::table('teacher_tap_logs', function (Blueprint $table) {
            $table->dropColumn('work_substitution_period_id');
        });
    }
};
