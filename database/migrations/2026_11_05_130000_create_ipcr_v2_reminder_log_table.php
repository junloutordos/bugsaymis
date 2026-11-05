<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IPCR V2 progress monitoring, phase 5. Additive only (blue-green safe): a durable record of which reminder stage was
 * already sent for which record and cycle, so the daily command never repeats itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ipcr_v2_reminder_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ipcr_v2_id')->constrained('ipcr_v2_records')->cascadeOnDelete();
            $table->string('cycle_key', 12);
            // ratee_due | ratee_overdue | rater_overdue | escalated | rater_review
            $table->string('stage', 20);
            $table->foreignId('recipient_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['ipcr_v2_id', 'cycle_key', 'stage'], 'ipcr_v2_rl_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ipcr_v2_reminder_log');
    }
};
