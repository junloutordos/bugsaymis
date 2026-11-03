<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partial cancellation of a multi-date leave (e.g. a Wellness Leave filed for several separate days).
 *
 *  cancellation_dates     the dates a PENDING cancellation request asks to drop (null = the whole application)
 *  original_dates         the dates as filed, kept the first time dates are trimmed
 *  original_days_applied  the days as filed, kept the first time dates are trimmed
 *
 * Additive and nullable only, so the currently deployed code keeps working during a blue/green rollout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->json('cancellation_dates')->nullable()->after('cancellation_status');
            $table->json('original_dates')->nullable()->after('dates');
            $table->decimal('original_days_applied', 6, 2)->nullable()->after('days_applied');
        });
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn(['cancellation_dates', 'original_dates', 'original_days_applied']);
        });
    }
};
