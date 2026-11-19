<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hazard Pay employee review: one statement per roster employee per period,
 * the feedback thread, and the review-window columns. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hazard_employee_statements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('review_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('revision')->default(1);
            $table->longText('snapshot');
            // sent | viewed | confirmed | concern | resolved | no_response
            $table->string('status', 16)->default('sent');
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            // queued | sent | failed
            $table->string('email_status', 10)->nullable();
            $table->text('email_error')->nullable();
            $table->timestamps();

            $table->unique(['review_id', 'user_id'], 'hazard_statements_unique');
            $table->index('user_id');
        });

        Schema::create('hazard_statement_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('statement_id');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedBigInteger('author_id')->nullable();
            // confirm | concern | reply | decision
            $table->string('kind', 12);
            $table->text('body')->nullable();
            $table->json('days')->nullable();
            $table->string('evidence_key')->nullable();
            // accepted | adjusted | declined
            $table->string('decision', 10)->nullable();
            $table->timestamps();

            $table->index('statement_id');
        });

        Schema::table('hazard_period_reviews', function (Blueprint $table) {
            $table->timestamp('employee_review_opened_at')->nullable()->after('endorsed_at');
            $table->date('feedback_deadline')->nullable()->after('employee_review_opened_at');
            $table->timestamp('employee_review_closed_at')->nullable()->after('feedback_deadline');
        });
    }

    public function down(): void
    {
        Schema::table('hazard_period_reviews', function (Blueprint $table) {
            $table->dropColumn(['employee_review_opened_at', 'feedback_deadline', 'employee_review_closed_at']);
        });
        Schema::dropIfExists('hazard_statement_messages');
        Schema::dropIfExists('hazard_employee_statements');
    }
};
