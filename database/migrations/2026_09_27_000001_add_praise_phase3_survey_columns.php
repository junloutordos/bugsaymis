<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->unsignedInteger('rater_student_id')->nullable()->after('rater_id');
            $table->json('item_scores')->nullable()->after('score');
            $table->unique(['nomination_id', 'criterion_id', 'rater_student_id'], 'praise_scores_student_unique');
        });

        DB::statement('ALTER TABLE praise_criterion_scores MODIFY rater_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE praise_criterion_scores DROP FOREIGN KEY praise_criterion_scores_rater_id_foreign');
        DB::statement('ALTER TABLE praise_criterion_scores ADD CONSTRAINT praise_criterion_scores_rater_id_foreign FOREIGN KEY (rater_id) REFERENCES users (id) ON DELETE CASCADE');

        Schema::create('praise_survey_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('criterion_id')->constrained('praise_award_criteria')->cascadeOnDelete();
            $table->string('label');
            $table->string('audience')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['criterion_id', 'audience', 'sort_order']);
        });

        Schema::create('praise_survey_rosters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('praise_nominations')->cascadeOnDelete();
            $table->foreignId('criterion_id')->constrained('praise_award_criteria')->cascadeOnDelete();
            $table->enum('respondent_type', ['student', 'user']);
            $table->unsignedInteger('student_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('rater_source')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['nomination_id', 'criterion_id', 'student_id'], 'praise_survey_roster_student_unique');
            $table->unique(['nomination_id', 'criterion_id', 'user_id'], 'praise_survey_roster_user_unique');
        });

        // Phase 3 addition: a student-triggered nomination status transition (e.g. the last
        // survey response completing the participation threshold) has no User to attribute
        // -- and per the privacy design, never should. Nullable actor_id lets that log entry
        // exist with no named actor instead of failing outright.
        DB::statement('ALTER TABLE recognition_logs MODIFY actor_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE recognition_logs DROP FOREIGN KEY recognition_logs_actor_id_foreign');
        DB::statement('ALTER TABLE recognition_logs ADD CONSTRAINT recognition_logs_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE recognition_logs DROP FOREIGN KEY recognition_logs_actor_id_foreign');
        DB::statement('ALTER TABLE recognition_logs MODIFY actor_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE recognition_logs ADD CONSTRAINT recognition_logs_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE CASCADE');

        Schema::dropIfExists('praise_survey_rosters');
        Schema::dropIfExists('praise_survey_questions');

        DB::statement('ALTER TABLE praise_criterion_scores DROP FOREIGN KEY praise_criterion_scores_rater_id_foreign');
        DB::statement('ALTER TABLE praise_criterion_scores MODIFY rater_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE praise_criterion_scores ADD CONSTRAINT praise_criterion_scores_rater_id_foreign FOREIGN KEY (rater_id) REFERENCES users (id) ON DELETE CASCADE');

        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->dropUnique('praise_scores_student_unique');
            $table->dropColumn(['rater_student_id', 'item_scores']);
        });
    }
};
