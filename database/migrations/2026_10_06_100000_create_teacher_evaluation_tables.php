<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('teacher_eval_forms')) {
            Schema::create('teacher_eval_forms', function (Blueprint $t) {
                $t->id();
                $t->string('code', 40);
                $t->string('version', 40);
                $t->date('revision_date')->nullable();
                $t->enum('status', ['draft', 'published'])->default('draft');
                $t->timestamp('locked_at')->nullable();
                $t->timestamps();
                $t->unique(['code', 'version'], 'tef_code_version_uq');
            });
        }

        if (! Schema::hasTable('teacher_eval_sections')) {
            Schema::create('teacher_eval_sections', function (Blueprint $t) {
                $t->id();
                $t->foreignId('form_id')->constrained('teacher_eval_forms')->cascadeOnDelete();
                $t->unsignedTinyInteger('number');
                $t->string('title', 200);
                $t->unsignedTinyInteger('weight');
                $t->unsignedTinyInteger('sort_order')->default(0);
                $t->unique(['form_id', 'number'], 'tes_form_number_uq');
            });
        }

        if (! Schema::hasTable('teacher_eval_items')) {
            Schema::create('teacher_eval_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('section_id')->constrained('teacher_eval_sections')->cascadeOnDelete();
                $t->unsignedTinyInteger('number');
                $t->string('text', 500);
                $t->unsignedTinyInteger('sort_order')->default(0);
            });
        }

        if (! Schema::hasTable('teacher_eval_periods')) {
            Schema::create('teacher_eval_periods', function (Blueprint $t) {
                $t->id();
                $t->foreignId('school_year_id')->constrained('school_years');
                $t->foreignId('academic_term_id')->constrained('academic_terms');
                $t->foreignId('form_id')->constrained('teacher_eval_forms');
                $t->string('name', 120);
                $t->date('opens_on')->nullable();
                $t->date('closes_on')->nullable();
                $t->enum('status', ['draft', 'open', 'closed', 'finalized'])->default('draft');
                $t->timestamp('opened_at')->nullable();
                $t->unsignedBigInteger('opened_by')->nullable();
                $t->timestamp('closed_at')->nullable();
                $t->unsignedBigInteger('closed_by')->nullable();
                $t->timestamp('finalized_at')->nullable();
                $t->unsignedBigInteger('finalized_by')->nullable();
                $t->timestamps();
            });
        }

        // No timestamps: ordering/timestamps must not let anyone correlate a task to a response.
        if (! Schema::hasTable('teacher_eval_tasks')) {
            Schema::create('teacher_eval_tasks', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedInteger('student_id');
                $t->unsignedBigInteger('load_assignment_id')->nullable();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('subject_id');
                $t->unsignedInteger('section_id')->nullable();
                $t->unsignedTinyInteger('grade_level');
                $t->enum('status', ['pending', 'in_progress', 'submitted', 'excused'])->default('pending');
                $t->json('draft')->nullable();
                $t->date('submitted_on')->nullable();
                $t->string('excuse_reason', 255)->nullable();
                $t->unique(['period_id', 'student_id', 'load_assignment_id'], 'tet_period_student_load_uq');
                $t->index(['period_id', 'status'], 'tet_period_status_idx');
                $t->index(['period_id', 'teacher_id'], 'tet_period_teacher_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_responses')) {
            Schema::create('teacher_eval_responses', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('subject_id');
                $t->unsignedInteger('section_id')->nullable();
                $t->unsignedTinyInteger('grade_level');
                $t->text('strengths')->nullable();
                $t->text('suggestions')->nullable();
                $t->boolean('strengths_hidden')->default(false);
                $t->boolean('suggestions_hidden')->default(false);
                $t->unsignedBigInteger('moderated_by')->nullable();
                $t->index(['period_id', 'teacher_id', 'subject_id', 'grade_level'], 'ter_group_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_response_items')) {
            Schema::create('teacher_eval_response_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('response_id')->constrained('teacher_eval_responses')->cascadeOnDelete();
                $t->unsignedBigInteger('item_id');
                $t->unsignedTinyInteger('score');
                $t->unique(['response_id', 'item_id'], 'teri_response_item_uq');
            });
        }

        if (! Schema::hasTable('teacher_eval_results')) {
            Schema::create('teacher_eval_results', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('subject_id');
                $t->unsignedTinyInteger('grade_level');
                $t->unsignedInteger('respondent_count')->default(0);
                $t->unsignedInteger('enrolled_count')->default(0);
                $t->json('item_scores')->nullable();
                $t->json('section_scores')->nullable();
                $t->json('section_breakdown')->nullable();
                $t->decimal('gwa', 6, 4)->nullable();
                $t->boolean('comments_visible_to_teacher')->default(false);
                $t->text('remarks_positive')->nullable();
                $t->text('remarks_suggestions')->nullable();
                $t->enum('remarks_status', ['none', 'draft', 'approved'])->default('none');
                $t->timestamp('released_at')->nullable();
                $t->unsignedBigInteger('released_by')->nullable();
                $t->unsignedSmallInteger('release_version')->default(0);
                $t->timestamps();
                $t->unique(['period_id', 'teacher_id', 'subject_id', 'grade_level'], 'terz_group_uq');
            });
        }
    }

    public function down(): void
    {
        foreach (['results', 'response_items', 'responses', 'tasks', 'periods', 'items', 'sections', 'forms'] as $name) {
            Schema::dropIfExists("teacher_eval_{$name}");
        }
    }
};
