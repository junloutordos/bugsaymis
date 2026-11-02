<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('payroll_no', 30)->unique();
            $table->string('fund_cluster', 20)->default('01101101');
            $table->string('ors_burs_no', 60)->nullable();
            $table->string('jev_no', 60)->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedSmallInteger('attendance_year');
            $table->unsignedTinyInteger('attendance_month');
            $table->json('totals_json')->nullable();
            $table->timestamp('computed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['year', 'month']);
        });

        Schema::create('payroll_period_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('payroll_periods')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('serial')->default(0);
            $table->string('section', 10);        // STAFF | FACULTY
            $table->string('name');
            $table->string('position')->nullable();
            $table->decimal('basic', 12, 2)->default(0);
            $table->decimal('pera', 12, 2)->default(0);
            $table->decimal('gross', 12, 2)->default(0);
            $table->decimal('total_deductions', 12, 2)->default(0);
            $table->decimal('net', 12, 2)->default(0);
            $table->decimal('first_half', 12, 2)->default(0);
            $table->decimal('second_half', 12, 2)->default(0);
            $table->boolean('is_manual_add')->default(false);
            $table->string('salary_source', 30)->nullable();
            $table->string('salary_ref')->nullable();
            $table->unsignedSmallInteger('days_employed')->nullable();
            $table->unsignedSmallInteger('days_in_month')->nullable();
            $table->json('flags_json')->nullable();
            $table->timestamps();

            $table->unique(['period_id', 'user_id']);
        });

        Schema::create('payroll_line_amounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('line_id')->constrained('payroll_period_lines')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('payroll_components')->cascadeOnDelete();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('origin', 12)->default('auto');   // auto | feed | ledger | manual | override
            $table->decimal('auto_value', 12, 2)->nullable();
            $table->string('note')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['line_id', 'component_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_line_amounts');
        Schema::dropIfExists('payroll_period_lines');
        Schema::dropIfExists('payroll_periods');
    }
};
