<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An employee's request to add or remove a Core/Support function on their IPCR, decided by their rater.
        Schema::create('employee_function_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ipcr_v2_id')->nullable()->constrained('ipcr_v2_records')->nullOnDelete();
            $table->string('action', 10);                       // add | remove
            $table->string('function_type', 10)->nullable();    // core | support (add)
            $table->string('label')->nullable();                // add
            $table->text('output_outcome')->nullable();
            $table->json('work_distribution_plan_ids')->nullable();  // the employee's choice
            $table->json('approved_plan_ids')->nullable();           // what the approver finalised
            $table->foreignId('employee_function_id')->nullable()->constrained('employee_functions')->nullOnDelete(); // remove
            $table->text('reason');
            $table->string('status', 12)->default('pending');   // pending | approved | declined | cancelled
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_function_requests');
    }
};
