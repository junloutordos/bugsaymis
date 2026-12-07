<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dtr_records', function (Blueprint $table) {
            // Employee tagged Partial Study Leave on a penned entry (justifies a missing log / late / undertime).
            $table->boolean('is_study_partial')->default(false)->after('travel_remarks');
        });

        DB::statement("
            ALTER TABLE dtr_records
            MODIFY COLUMN attendance_status
            ENUM('present','absent','half_day','on_leave','on_official_business','suspended','holiday','wfh','on_study_leave')
            NOT NULL DEFAULT 'present'
        ");
    }

    public function down(): void
    {
        DB::statement("UPDATE dtr_records SET attendance_status = 'absent' WHERE attendance_status = 'on_study_leave'");

        DB::statement("
            ALTER TABLE dtr_records
            MODIFY COLUMN attendance_status
            ENUM('present','absent','half_day','on_leave','on_official_business','suspended','holiday','wfh')
            NOT NULL DEFAULT 'present'
        ");

        Schema::table('dtr_records', function (Blueprint $table) {
            $table->dropColumn('is_study_partial');
        });
    }
};
