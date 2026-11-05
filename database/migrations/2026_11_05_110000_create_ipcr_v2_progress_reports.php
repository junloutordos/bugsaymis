<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IPCR V2 progress monitoring, phase 3. Additive only (blue-green safe):
 *   - ipcr_rating_periods.progress_cadence (monthly | quarterly | off) with a default, so running code is unaffected
 *   - ipcr_v2_progress_reports   one submitted report per record per cycle (a month or a quarter)
 *   - ipcr_v2_progress_reviews   the rater's On track / At risk / Behind flag + comment per item, per report
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ipcr_rating_periods', function (Blueprint $table) {
            $table->string('progress_cadence', 12)->default('monthly')->after('is_current');
        });

        Schema::create('ipcr_v2_progress_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ipcr_v2_id')->constrained('ipcr_v2_records')->cascadeOnDelete();
            $table->string('cycle_key', 12);
            $table->date('cycle_start');
            $table->date('cycle_end');
            $table->text('narrative');
            $table->json('snapshot')->nullable();
            // submitted → reviewed | needs_action (→ submitted again on resubmission)
            $table->string('status', 20)->default('submitted');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reviewer_comment')->nullable();
            $table->timestamps();

            $table->unique(['ipcr_v2_id', 'cycle_key'], 'ipcr_v2_pr_cycle_unique');
            $table->index('status', 'ipcr_v2_pr_status_idx');
        });

        Schema::create('ipcr_v2_progress_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('progress_report_id')->constrained('ipcr_v2_progress_reports')->cascadeOnDelete();
            $table->foreignId('ipcr_v2_core_item_id')->nullable()->constrained('ipcr_v2_core_items')->cascadeOnDelete();
            $table->foreignId('ipcr_v2_support_item_id')->nullable()->constrained('ipcr_v2_support_items')->cascadeOnDelete();
            $table->string('flag', 12); // on_track | at_risk | behind
            $table->text('comment')->nullable();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['progress_report_id', 'ipcr_v2_core_item_id'], 'ipcr_v2_prev_core_unique');
            $table->unique(['progress_report_id', 'ipcr_v2_support_item_id'], 'ipcr_v2_prev_support_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ipcr_v2_progress_reviews');
        Schema::dropIfExists('ipcr_v2_progress_reports');
        Schema::table('ipcr_rating_periods', function (Blueprint $table) {
            $table->dropColumn('progress_cadence');
        });
    }
};
