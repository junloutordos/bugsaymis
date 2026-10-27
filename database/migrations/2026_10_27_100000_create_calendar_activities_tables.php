<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Calendar of Activities (SWR-2026-0003).
     *
     * calendar_activities: the programmed (planning-level) calendar. budget is
     *   hidden from general viewers; budget_remaining is what cancellations can
     *   still release to a replacement proposal. NOT the legacy `activities`
     *   table (Activity Planner).
     * calendar_activity_dates: one row per date so conflict checks are an
     *   indexed lookup (supports multi-day and non-contiguous dates).
     * calendar_proposals: a proponent's draft; moves draft → awaiting_confirmation
     *   → settled → logged (a Document Tracking doc) or reverted.
     */
    public function up(): void
    {
        Schema::create('calendar_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_year_id')->nullable()->constrained('school_years')->nullOnDelete();
            $table->string('kind', 20)->default('activity');          // activity | competition
            $table->string('title');
            $table->string('status', 20)->default('programmed');      // programmed|proposed|rescheduled|cancelled|completed
            $table->decimal('budget', 12, 2)->default(0);
            $table->decimal('budget_remaining', 12, 2)->default(0);
            $table->foreignId('proponent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->boolean('allows_concurrent')->default(false);
            $table->string('source', 20)->default('planning');        // planning | proposal
            $table->unsignedBigInteger('document_id')->nullable()->index();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_year_id', 'status']);
            $table->index('proponent_id');
        });

        Schema::create('calendar_activity_dates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_activity_id')->constrained('calendar_activities')->cascadeOnDelete();
            $table->date('date');
            $table->timestamps();

            $table->unique(['calendar_activity_id', 'date']);
            $table->index('date');
        });

        Schema::create('calendar_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proponent_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('calendar_activity_id')->nullable()->constrained('calendar_activities')->nullOnDelete();
            $table->string('kind', 20)->default('activity');          // activity | competition
            $table->string('title');
            $table->decimal('proposed_budget', 12, 2)->default(0);
            $table->json('proposed_dates')->nullable();
            $table->string('status', 24)->default('draft');           // draft|awaiting_confirmation|settled|logged|reverted
            $table->unsignedBigInteger('document_id')->nullable()->index();
            $table->timestamps();

            $table->index(['proponent_id', 'status']);
        });

        Schema::create('calendar_proposal_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained('calendar_proposals')->cascadeOnDelete();
            $table->foreignId('cancelled_activity_id')->constrained('calendar_activities')->cascadeOnDelete();
            $table->decimal('budget_released', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['proposal_id', 'cancelled_activity_id'], 'cal_prop_cancel_unique');
        });

        Schema::create('calendar_date_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained('calendar_proposals')->cascadeOnDelete();
            $table->foreignId('affected_activity_id')->constrained('calendar_activities')->cascadeOnDelete();
            $table->foreignId('holder_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('requested_dates');                          // the dates the proponent wants (taken from the holder)
            $table->json('new_dates')->nullable();                    // where the holder moves to, once they accept
            $table->string('status', 20)->default('pending');         // pending|accepted|rejected|escalated|expired
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedTinyInteger('depth')->default(1);
            $table->timestamp('due_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['holder_id', 'status']);
            $table->index(['status', 'due_at']);
        });

        Schema::create('calendar_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_activity_id')->constrained('calendar_activities')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('proposal_id')->nullable()->index();   // lets revert() find what a proposal changed
            $table->string('action', 40);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index(['calendar_activity_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_activity_logs');
        Schema::dropIfExists('calendar_date_change_requests');
        Schema::dropIfExists('calendar_proposal_cancellations');
        Schema::dropIfExists('calendar_proposals');
        Schema::dropIfExists('calendar_activity_dates');
        Schema::dropIfExists('calendar_activities');
    }
};
