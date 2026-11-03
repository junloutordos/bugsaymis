<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per approved partial cancellation: which dates were dropped from a leave application, why,
 * who asked and decided, and how many leave credits went back to the balance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_partial_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_application_id')->constrained('leave_applications')->cascadeOnDelete();
            $table->json('dates');
            $table->decimal('days', 6, 2)->comment('Leave days the cancelled dates carried (weekdays)');
            $table->decimal('credits_restored', 6, 3)->default(0)->comment('Credited back to the leave balance');
            $table->decimal('lwop_days_cancelled', 6, 3)->default(0)->comment('Without-pay days dropped (nothing to credit)');
            $table->text('reason')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_remarks')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_partial_cancellations');
    }
};
