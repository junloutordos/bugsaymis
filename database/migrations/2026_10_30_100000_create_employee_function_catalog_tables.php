<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Standard Core/Support functions for Non-Teaching personnel. Applying an entry copies it into
        // ordinary employee_functions rows (catalog_id marks the origin); targeting is stored as JSON lists.
        Schema::create('employee_function_catalog', function (Blueprint $table) {
            $table->id();
            $table->enum('function_type', ['core', 'support']);
            $table->string('label', 255);
            $table->string('output_outcome', 1000)->nullable();
            $table->decimal('default_weight_percent', 5, 2)->nullable();
            $table->json('positions')->nullable();
            $table->json('office_ids')->nullable();
            $table->json('division_ids')->nullable();
            $table->json('emp_categories')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'function_type']);
        });

        Schema::create('employee_function_catalog_plan', function (Blueprint $table) {
            $table->unsignedBigInteger('employee_function_catalog_id');
            $table->unsignedBigInteger('work_distribution_plan_id');
            $table->foreign('employee_function_catalog_id', 'efcp_cat_fk')
                ->references('id')->on('employee_function_catalog')->cascadeOnDelete();
            $table->foreign('work_distribution_plan_id', 'efcp_wdp_fk')
                ->references('id')->on('work_distribution_plans')->cascadeOnDelete();
            $table->primary(['employee_function_catalog_id', 'work_distribution_plan_id'], 'efcp_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_function_catalog_plan');
        Schema::dropIfExists('employee_function_catalog');
    }
};
