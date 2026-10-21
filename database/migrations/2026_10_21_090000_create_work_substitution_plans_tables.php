<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PSHS-00-F-HRU-34 Work Substitution Plan: one header per absence, one row per class covered.
        Schema::create('work_substitution_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained('users');
            $table->unsignedBigInteger('school_year_id')->nullable();
            $table->string('reason', 255);
            // draft → submitted → approved | returned (back to draft for revision) | cancelled
            $table->string('status', 20)->default('draft');
            // Supervisor snapshotted at submit time (unit head, or CID Chief when the teacher heads the unit).
            $table->unsignedBigInteger('approver_user_id')->nullable();
            $table->string('approver_position', 120)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('approved_by_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('returned_by_id')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->text('returned_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['teacher_id', 'status']);
            $table->index(['approver_user_id', 'status']);
        });

        Schema::create('work_substitution_plan_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('work_substitution_plans')->cascadeOnDelete();
            $table->date('date');
            // Set when the row was generated from the teacher's loading; null for a hand-added row.
            $table->unsignedBigInteger('class_schedule_id')->nullable();
            $table->unsignedBigInteger('section_id')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('classroom_id')->nullable();
            $table->string('section_label', 120);
            $table->string('room_label', 120)->nullable();
            $table->time('start_time');
            $table->time('end_time');
            $table->foreignId('substitute_user_id')->constrained('users');
            $table->text('activities');
            $table->text('expected_output');
            // Filled in by the substitute after the class.
            $table->boolean('accomplished')->default(false);
            $table->timestamp('accomplished_at')->nullable();
            $table->unsignedBigInteger('accomplished_by_id')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index(['substitute_user_id', 'date']);
            $table->index(['class_schedule_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_substitution_plan_periods');
        Schema::dropIfExists('work_substitution_plans');
    }
};
