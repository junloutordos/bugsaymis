<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CS Form 212 Revised 2026: "Present" tick on dated rows, work-experience salary/grade/step. Additive only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pds_work_experience', function (Blueprint $table) {
            $table->boolean('to_present')->default(false)->after('to_date');
            $table->decimal('monthly_salary', 12, 2)->nullable()->after('agency');
            $table->string('salary_grade', 10)->nullable()->after('monthly_salary');
            $table->string('salary_step', 10)->nullable()->after('salary_grade');
        });
        Schema::table('pds_voluntary_work', function (Blueprint $table) {
            $table->boolean('to_present')->default(false)->after('to_date');
        });
        Schema::table('pds_education', function (Blueprint $table) {
            $table->boolean('to_present')->default(false)->after('to');
        });
        Schema::table('pds', function (Blueprint $table) {
            $table->string('form_version', 8)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('pds', fn (Blueprint $t) => $t->dropColumn('form_version'));
        Schema::table('pds_education', fn (Blueprint $t) => $t->dropColumn('to_present'));
        Schema::table('pds_voluntary_work', fn (Blueprint $t) => $t->dropColumn('to_present'));
        Schema::table('pds_work_experience', fn (Blueprint $t) => $t->dropColumn(['to_present', 'monthly_salary', 'salary_grade', 'salary_step']));
    }
};
