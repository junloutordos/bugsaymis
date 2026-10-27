<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAT: the schedule students were last told about, kept so a week that is returned, edited and approved
 * again can tell them exactly what moved (see NotifyWatScheduleChangedStudentsJob).
 *
 * Purely additive and nullable — safe for the old (blue) code running during a deploy. A review mailed
 * before this column existed has no snapshot and keeps the old "mail the whole week again" behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->json('students_schedule_snapshot')->nullable()->after('students_notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->dropColumn('students_schedule_snapshot');
        });
    }
};
