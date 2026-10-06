<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('teacher_eval_conferences')) {
            Schema::create('teacher_eval_conferences', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('auh_id')->nullable();
                $t->enum('status', ['to_schedule', 'scheduled', 'held', 'cancelled'])->default('to_schedule');
                $t->timestamp('scheduled_at')->nullable();
                $t->string('venue', 160)->nullable();
                $t->timestamp('held_at')->nullable();
                $t->unsignedBigInteger('conducted_by')->nullable();
                $t->text('notes')->nullable();
                $t->timestamp('teacher_ack_at')->nullable();
                $t->text('teacher_comment')->nullable();
                $t->date('last_reminded_on')->nullable();
                $t->timestamps();
                $t->unique(['period_id', 'teacher_id'], 'tec_period_teacher_uq');
                $t->index('status', 'tec_status_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_improvement_plans')) {
            Schema::create('teacher_eval_improvement_plans', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('auh_id')->nullable();
                $t->enum('status', ['draft', 'awaiting_teacher', 'awaiting_auh', 'awaiting_chief', 'approved', 'completed'])->default('draft');
                $t->text('return_note')->nullable();
                $t->timestamp('teacher_agreed_at')->nullable();
                $t->timestamp('auh_confirmed_at')->nullable();
                $t->unsignedBigInteger('auh_confirmed_by')->nullable();
                $t->timestamp('chief_approved_at')->nullable();
                $t->unsignedBigInteger('chief_approved_by')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->date('last_reminded_on')->nullable();
                $t->timestamps();
                $t->unique(['period_id', 'teacher_id'], 'tep_period_teacher_uq');
                $t->index('status', 'tep_status_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_plan_actions')) {
            Schema::create('teacher_eval_plan_actions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('plan_id')->constrained('teacher_eval_improvement_plans')->cascadeOnDelete();
                $t->unsignedBigInteger('section_id')->nullable();
                $t->string('focus', 200);
                $t->text('action');
                $t->string('timeline', 160)->nullable();
                $t->date('due_date')->nullable();
                $t->enum('status', ['pending', 'in_progress', 'done', 'dropped'])->default('pending');
                $t->text('progress_note')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->date('last_reminded_on')->nullable();
                $t->timestamps();
                $t->index(['plan_id', 'status'], 'tepa_plan_status_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_filings')) {
            Schema::create('teacher_eval_filings', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->unique()->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->string('file_code', 40)->default('R-13-CID-206');
                $t->timestamp('filed_at');
                $t->unsignedBigInteger('filed_by');
                $t->unsignedInteger('incomplete_count')->default(0);
                $t->unsignedSmallInteger('version')->default(1);
                $t->string('packet_s3_key', 255)->nullable();
                $t->string('scan_s3_key', 255)->nullable();
                $t->timestamp('hr_notified_at')->nullable();
                $t->unsignedInteger('hr_recipient_count')->default(0);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('teacher_eval_reminder_runs')) {
            Schema::create('teacher_eval_reminder_runs', function (Blueprint $t) {
                $t->id();
                $t->timestamp('ran_at');
                $t->unsignedInteger('sent_count')->default(0);
            });
        }
    }

    public function down(): void
    {
        foreach (['reminder_runs', 'filings', 'plan_actions', 'improvement_plans', 'conferences'] as $name) {
            Schema::dropIfExists("teacher_eval_{$name}");
        }
    }
};
