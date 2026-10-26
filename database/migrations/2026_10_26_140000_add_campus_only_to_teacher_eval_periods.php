<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('teacher_eval_periods', 'campus_only')) {
            return;
        }

        Schema::table('teacher_eval_periods', function (Blueprint $table) {
            $table->boolean('campus_only')->default(true)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('teacher_eval_periods', function (Blueprint $table) {
            $table->dropColumn('campus_only');
        });
    }
};
