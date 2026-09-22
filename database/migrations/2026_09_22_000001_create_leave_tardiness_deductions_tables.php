<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_tardiness_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->unsignedSmallInteger('revision')->default(1);
            $table->string('basis', 20)->default('leave_credit')->comment('leave_credit | salary');

            $table->unsignedSmallInteger('days_late')->default(0);
            $table->decimal('late_minutes', 8, 2)->default(0);
            $table->decimal('undertime_minutes', 8, 2)->default(0);
            $table->decimal('excluded_minutes', 8, 2)->default(0);
            $table->unsignedInteger('chargeable_minutes_vl')->default(0);
            $table->unsignedInteger('chargeable_minutes_sl')->default(0);

            $table->decimal('day_equivalent', 8, 3)->default(0);
            $table->decimal('charged_vl', 8, 3)->default(0);
            $table->decimal('charged_sl', 8, 3)->default(0);
            $table->decimal('lwop_days', 8, 3)->default(0);

            $table->decimal('monthly_salary', 12, 2)->nullable();
            $table->string('salary_source', 20)->nullable()->comment('payroll_upload | salary_grade | manual');
            $table->string('salary_source_ref', 100)->nullable();
            $table->decimal('daily_rate', 12, 2)->nullable();
            $table->decimal('salary_deduction_amount', 12, 2)->default(0);

            $table->string('status', 12)->default('draft')->comment('draft | posted | voided');
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->foreignId('vl_transaction_id')->nullable()->constrained('leave_credit_transactions')->nullOnDelete();
            $table->foreignId('sl_transaction_id')->nullable()->constrained('leave_credit_transactions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'year', 'month', 'revision'], 'lt_deductions_unique');
            $table->index(['year', 'month', 'status'], 'lt_deductions_period_idx');
        });

        Schema::create('leave_tardiness_deduction_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deduction_id')->constrained('leave_tardiness_deductions')->cascadeOnDelete();
            $table->foreignId('dtr_record_id')->nullable()->constrained('dtr_records')->nullOnDelete();
            $table->date('work_date');
            $table->decimal('late_minutes', 6, 2)->default(0);
            $table->decimal('undertime_minutes', 6, 2)->default(0);
            $table->boolean('is_excluded')->default(false);
            $table->string('exclusion_reason')->nullable();
            $table->string('charge_to', 2)->default('VL')->comment('VL | SL');
            $table->foreignId('sl_application_id')->nullable()->constrained('leave_applications')->nullOnDelete();
            $table->timestamps();

            $table->unique(['deduction_id', 'work_date'], 'lt_lines_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_tardiness_deduction_lines');
        Schema::dropIfExists('leave_tardiness_deductions');
    }
};
