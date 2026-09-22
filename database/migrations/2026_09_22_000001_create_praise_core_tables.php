<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rewards', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });

        Schema::dropIfExists('reward_evaluations');
        Schema::dropIfExists('reward_approvals');
        Schema::dropIfExists('reward_nominations');
        Schema::dropIfExists('reward_types');

        Schema::create('praise_award_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('official_form_no')->nullable();
            $table->enum('level', ['campus', 'system'])->default('campus');
            $table->enum('category', ['individual', 'team'])->default('individual');
            $table->enum('scoring_mode', ['scored', 'eligibility_only'])->default('scored');
            $table->unsignedTinyInteger('min_years_employed')->nullable();
            $table->unsignedTinyInteger('min_vs_rating_periods')->nullable();
            $table->boolean('requires_clearance')->default(true);
            $table->unsignedTinyInteger('min_evaluators')->default(1);
            $table->decimal('campus_cash_prize_max', 10, 2)->nullable();
            $table->string('campus_incentive_note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index('is_active');
            $table->index('level');
        });

        Schema::create('praise_award_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_type_id')->constrained('praise_award_types')->cascadeOnDelete();
            $table->string('label');
            $table->text('description')->nullable();
            $table->decimal('weight', 5, 2);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('sub_criteria')->nullable();
            $table->timestamps();

            $table->index(['award_type_id', 'sort_order']);
        });

        Schema::create('praise_nominations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_type_id')->constrained('praise_award_types')->cascadeOnDelete();
            $table->enum('level', ['campus', 'system'])->default('campus');
            $table->foreignId('nominee_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('nominated_by')->constrained('users')->cascadeOnDelete();
            $table->json('team_members')->nullable();
            $table->json('narrative_fields');
            $table->json('supporting_documents')->nullable();
            $table->json('qualification_snapshot')->nullable();
            $table->enum('status', [
                'draft', 'submitted', 'screened_pass', 'screened_fail',
                'under_evaluation', 'evaluated', 'approved', 'rejected', 'awarded',
            ])->default('submitted');
            $table->string('period')->nullable();
            $table->text('remarks')->nullable();
            $table->string('pdf_path')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('status');
            $table->index(['nominee_id', 'award_type_id']);
            $table->index('nominated_by');
        });

        Schema::create('praise_criterion_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('praise_nominations')->cascadeOnDelete();
            $table->foreignId('criterion_id')->constrained('praise_award_criteria')->cascadeOnDelete();
            $table->foreignId('rater_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('score', 5, 2);
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->unique(['nomination_id', 'criterion_id', 'rater_id'], 'praise_scores_unique');
        });

        Schema::create('praise_committee_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('level', ['campus', 'system'])->default('campus');
            $table->string('seat');
            $table->boolean('is_chairperson')->default(false);
            $table->boolean('is_secretariat')->default(false);
            $table->date('active_from');
            $table->date('active_until')->nullable();
            $table->timestamps();

            $table->index(['level', 'active_from', 'active_until'], 'praise_committee_active_idx');
        });

        Schema::table('rewards', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('praise_nominations')->cascadeOnDelete();
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('praise_nominations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rewards', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });

        Schema::dropIfExists('praise_committee_members');
        Schema::dropIfExists('praise_criterion_scores');
        Schema::dropIfExists('praise_nominations');
        Schema::dropIfExists('praise_award_criteria');
        Schema::dropIfExists('praise_award_types');

        Schema::create('reward_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('category', ['individual', 'team'])->default('individual');
            $table->enum('type', ['monetary', 'non_monetary', 'mixed'])->default('non_monetary');
            $table->text('criteria')->nullable();
            $table->enum('frequency', ['monthly', 'quarterly', 'annual', 'ad_hoc'])->default('annual');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index('category');
            $table->index('frequency');
            $table->index('is_active');
        });

        Schema::create('reward_nominations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reward_type_id')->constrained('reward_types')->cascadeOnDelete();
            $table->foreignId('nominee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('nominated_by')->constrained('users')->cascadeOnDelete();
            $table->text('justification');
            $table->json('supporting_documents')->nullable();
            $table->enum('status', ['pending', 'screened', 'evaluated', 'approved', 'rejected'])->default('pending');
            $table->string('period')->nullable();
            $table->string('team_name')->nullable();
            $table->text('remarks')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('status');
            $table->index(['nominee_id', 'reward_type_id']);
            $table->index('nominated_by');
        });

        Schema::create('reward_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('reward_nominations')->cascadeOnDelete();
            $table->foreignId('evaluator_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('score')->nullable();
            $table->text('remarks')->nullable();
            $table->enum('evaluation_stage', ['screening', 'final'])->default('screening');
            $table->json('criterion_scores')->nullable();
            $table->timestamps();

            $table->unique(['nomination_id', 'evaluator_id', 'evaluation_stage'], 'reward_evals_unique');
            $table->index('evaluation_stage');
            $table->index('evaluator_id');
        });

        Schema::create('reward_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('reward_nominations')->cascadeOnDelete();
            $table->foreignId('approver_id')->constrained('users')->cascadeOnDelete();
            $table->enum('decision', ['approved', 'rejected', 'deferred'])->nullable();
            $table->text('remarks')->nullable();
            $table->enum('level', ['committee', 'head_of_office'])->default('committee');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['nomination_id', 'level']);
            $table->index(['nomination_id', 'decision']);
            $table->index('level');
        });

        Schema::table('rewards', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('reward_nominations')->cascadeOnDelete();
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('reward_nominations')->cascadeOnDelete();
        });
    }
};
