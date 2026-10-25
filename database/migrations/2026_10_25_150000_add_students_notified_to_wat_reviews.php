<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAT: students are emailed their week's schedule once the CID Chief approves it.
 *
 * students_notified_cycle records which review cycle was mailed, so a duplicate dispatch can never
 * send twice while a returned-and-re-approved week (cycle + 1) is mailed again as an update.
 *
 * Purely additive and nullable — safe for the old (blue) code running during a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->unsignedSmallInteger('students_notified_cycle')->nullable()->after('last_reminded_at');
            $table->timestamp('students_notified_at')->nullable()->after('students_notified_cycle');
        });
    }

    public function down(): void
    {
        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->dropColumn(['students_notified_cycle', 'students_notified_at']);
        });
    }
};
