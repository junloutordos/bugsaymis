<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partial-day holidays + the "work_suspension" type.
 *
 * Expand-only (blue/green safe): existing rows default to coverage = 'full', which
 * is exactly how the currently deployed code already reads them. The new enum value
 * is appended, so old code that meets such a row simply treats it as a regular day.
 *
 *  coverage 'full'  whole day (default)
 *           'am'    morning, midnight - 12:00 (fixed cutoff)
 *           'pm'    afternoon, 12:00 - midnight
 *           'range' explicit start_time - end_time
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('holidays', function (Blueprint $table) {
            $table->string('coverage', 10)->default('full')->after('type')
                ->comment('full | am | pm | range — the part of the day with no work expected');
            $table->time('start_time')->nullable()->after('coverage');
            $table->time('end_time')->nullable()->after('start_time');
        });

        DB::statement("
            ALTER TABLE holidays
            MODIFY COLUMN type
            ENUM('regular','special_non_working','special_working','local','work_suspension')
            NOT NULL DEFAULT 'regular'
        ");
    }

    public function down(): void
    {
        // The value cannot stay in the enum; 'local' carries no DTR effect.
        DB::statement("UPDATE holidays SET type = 'local' WHERE type = 'work_suspension'");

        DB::statement("
            ALTER TABLE holidays
            MODIFY COLUMN type
            ENUM('regular','special_non_working','special_working','local')
            NOT NULL DEFAULT 'regular'
        ");

        Schema::table('holidays', function (Blueprint $table) {
            $table->dropColumn(['coverage', 'start_time', 'end_time']);
        });
    }
};
