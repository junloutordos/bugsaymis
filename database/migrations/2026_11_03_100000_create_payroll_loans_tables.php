<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('payroll_components')->cascadeOnDelete();
            $table->string('lender', 12);                       // GSIS | PAGIBIG | LANDBANK | COOP | OTHER
            $table->string('reference_no', 60)->nullable();
            $table->decimal('principal', 12, 2)->nullable();
            $table->decimal('monthly_amortization', 12, 2);
            $table->unsignedSmallInteger('term_months')->nullable();
            $table->date('start_period');
            $table->date('end_period')->nullable();
            $table->decimal('opening_balance', 12, 2)->nullable();
            $table->decimal('balance', 12, 2)->nullable();      // null = unknown
            $table->string('status', 12)->default('active');    // active | paused | completed | cancelled
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['component_id', 'status']);
        });

        Schema::create('payroll_loan_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('payroll_loans')->cascadeOnDelete();
            $table->foreignId('period_id')->nullable()->constrained('payroll_periods')->nullOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2)->nullable();
            $table->string('source', 12);                       // period | adjustment | import
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['loan_id', 'period_id', 'source']);   // period postings idempotent; adjustments (period_id NULL) repeat freely
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_loan_entries');
        Schema::dropIfExists('payroll_loans');
    }
};
