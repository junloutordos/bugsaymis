<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A suspension can cover only part of a day (e.g. 8:00–12:00 for an activity). Both columns null = the whole
     * day, as every existing row. Only classes whose time overlaps the window are suspended; the rest of the day
     * still needs attendance.
     */
    public function up(): void
    {
        if (Schema::hasColumn('school_calendar_events', 'start_time')) {
            return;
        }

        Schema::table('school_calendar_events', function (Blueprint $table) {
            $table->time('start_time')->nullable()->after('grade_level');
            $table->time('end_time')->nullable()->after('start_time');
        });
    }

    public function down(): void
    {
        Schema::table('school_calendar_events', function (Blueprint $table) {
            $table->dropColumn(['start_time', 'end_time']);
        });
    }
};
