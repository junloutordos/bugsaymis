<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audience of a holiday. 'all' (every employee, as every existing row) or one exact
 * users.emp_category value: 'Plantilla Teaching', 'Plantilla Non-Teaching', 'COS Teaching',
 * 'COS Non Teaching'. Only work suspensions are created with a narrower audience.
 *
 * The unique key widens from (date, type) to (date, type, audience) so e.g. a Teaching
 * and a Non-Teaching work suspension can share a date. Expand-only for blue/green: old
 * code never relied on the narrower key beyond the DB guard, and reads every row as 'all'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('holidays', function (Blueprint $table) {
            $table->string('applies_to', 60)->default('all')->after('type')
                ->comment("'all' or an exact users.emp_category");
        });

        Schema::table('holidays', function (Blueprint $table) {
            $table->unique(['holiday_date', 'type', 'applies_to'], 'holidays_date_type_audience_unique');
            $table->dropUnique('holidays_date_type_unique');
        });
    }

    public function down(): void
    {
        $clash = DB::table('holidays')
            ->select('holiday_date', 'type')
            ->groupBy('holiday_date', 'type')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($clash) {
            throw new RuntimeException(
                'Cannot roll back: several holidays share a date and type with different audiences. Merge or delete them first.'
            );
        }

        Schema::table('holidays', function (Blueprint $table) {
            $table->unique(['holiday_date', 'type'], 'holidays_date_type_unique');
            $table->dropUnique('holidays_date_type_audience_unique');
        });

        Schema::table('holidays', function (Blueprint $table) {
            $table->dropColumn('applies_to');
        });
    }
};
