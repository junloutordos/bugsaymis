<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Progress reports are owed only for cycles that end on or after this date. Without it, turning the feature on in a
 * period that is already months old would mark every employee overdue for every past month on day one.
 * NULL = owed from the period start / target approval (the behaviour for periods created from now on).
 * Existing open periods start from the first day of the month in which this migration runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ipcr_rating_periods', function (Blueprint $table) {
            $table->date('progress_reports_start')->nullable()->after('progress_cadence');
        });

        DB::table('ipcr_rating_periods')->where('status', 'open')->update(['progress_reports_start' => now()->startOfMonth()->toDateString()]);
    }

    public function down(): void
    {
        Schema::table('ipcr_rating_periods', function (Blueprint $table) {
            $table->dropColumn('progress_reports_start');
        });
    }
};
