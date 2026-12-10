<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seaap_periods')) {
            Schema::create('seaap_periods', function (Blueprint $t) {
                $t->id();
                $t->foreignId('school_year_id')->constrained('school_years');
                $t->foreignId('academic_term_id')->constrained('academic_terms');
                $t->string('instrument_version', 20);
                $t->string('name', 120);
                $t->date('opens_on')->nullable();
                $t->date('closes_on')->nullable();
                $t->enum('status', ['draft', 'open', 'closed'])->default('draft');
                $t->boolean('campus_only')->default(true);
                $t->timestamp('opened_at')->nullable();
                $t->unsignedBigInteger('opened_by')->nullable();
                $t->timestamp('closed_at')->nullable();
                $t->unsignedBigInteger('closed_by')->nullable();
                $t->timestamps();
                $t->unique('academic_term_id', 'seaap_periods_term_uq');
            });
        }

        // No timestamps: nothing here may let anyone line a task up with a response.
        if (! Schema::hasTable('seaap_tasks')) {
            Schema::create('seaap_tasks', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('seaap_periods')->cascadeOnDelete();
                $t->unsignedInteger('student_id');
                $t->unsignedBigInteger('alp_program_cycle_id');
                $t->unsignedBigInteger('adviser_id');
                $t->enum('status', ['pending', 'in_progress', 'submitted'])->default('pending');
                $t->boolean('acknowledged')->default(false);
                $t->json('draft')->nullable();
                $t->date('submitted_on')->nullable();
                $t->unique(['period_id', 'student_id'], 'seaap_tasks_period_student_uq');
                $t->index(['period_id', 'alp_program_cycle_id'], 'seaap_tasks_period_cycle_idx');
            });
        }

        // The anonymous answers: no student, no task, no time, and a random id so row order says nothing.
        if (! Schema::hasTable('seaap_responses')) {
            Schema::create('seaap_responses', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignId('period_id')->constrained('seaap_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('alp_program_cycle_id');
                $t->unsignedBigInteger('adviser_id');
                $t->json('answers');
                $t->text('strengths');
                $t->text('suggestions');
                $t->boolean('strengths_hidden')->default(false);
                $t->boolean('suggestions_hidden')->default(false);
                $t->index(['period_id', 'alp_program_cycle_id'], 'seaap_responses_period_cycle_idx');
            });
        }

        if (! Schema::hasTable('seaap_releases')) {
            Schema::create('seaap_releases', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('seaap_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('alp_program_cycle_id');
                $t->unsignedBigInteger('adviser_id');
                $t->unsignedBigInteger('released_by');
                $t->timestamp('released_at');
                $t->unique(['period_id', 'alp_program_cycle_id', 'adviser_id'], 'seaap_releases_unit_uq');
            });
        }
    }

    public function down(): void
    {
        foreach (['releases', 'responses', 'tasks', 'periods'] as $name) {
            Schema::dropIfExists("seaap_{$name}");
        }
    }
};
