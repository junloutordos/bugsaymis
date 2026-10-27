<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Teacher reschedule requests for plotted assessments (WAT), plus the review-side bookkeeping that
 * lets the Homeroom Coordinator regenerate and re-sign a week after an accepted reschedule.
 * Additive only — safe alongside the running (blue) code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wat_reschedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('class_record_assessment_id')->index();
            $table->unsignedBigInteger('class_record_id')->index();
            $table->unsignedBigInteger('section_id')->index();
            $table->unsignedBigInteger('school_year_id');
            $table->date('from_date');
            $table->date('to_date');
            $table->date('from_week');
            $table->date('to_week');
            $table->string('reason_code', 32);
            $table->text('reason_note')->nullable();
            $table->string('status', 16)->default('pending');
            $table->boolean('announced')->default(false);
            $table->unsignedBigInteger('requested_by_id');
            $table->unsignedBigInteger('decided_by_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('students_requested_at')->nullable();
            $table->timestamp('students_confirmed_at')->nullable();
            $table->timestamp('students_declined_at')->nullable();
            $table->timestamps();

            $table->index(['school_year_id', 'status'], 'wat_reschedules_sy_status_idx');
            $table->index('from_week');
            $table->index('to_week');
        });

        Schema::create('wat_reschedule_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('wat_reschedule_id');
            $table->unsignedBigInteger('wat_review_id');
            $table->unsignedSmallInteger('covered_cycle')->nullable();
            $table->timestamps();

            $table->unique(['wat_reschedule_id', 'wat_review_id'], 'wat_reschedule_reviews_unique');
            $table->index('wat_review_id');
        });

        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->unsignedSmallInteger('revision_no')->default(0)->after('cycle');
            $table->timestamp('revision_pending_at')->nullable()->after('revision_no');
        });
    }

    public function down(): void
    {
        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->dropColumn(['revision_no', 'revision_pending_at']);
        });
        Schema::dropIfExists('wat_reschedule_reviews');
        Schema::dropIfExists('wat_reschedules');
    }
};
