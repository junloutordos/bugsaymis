<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks an attendance row as resolved by a Registrar closure (no slip). Plain indexed
     * nullable column with no FK constraint: adding a FK to these large tables forces a table
     * copy, whereas a nullable column + index is an in-place change. Additive only.
     */
    private const TABLES = [
        'homeroom_attendance_records',
        'homeroom_flag_attendance_records',
        'class_record_attendance_records',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('admission_slip_closure_id')->nullable()->after('admission_slip_id');
                $table->index('admission_slip_closure_id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex($name.'_admission_slip_closure_id_index');
                $table->dropColumn('admission_slip_closure_id');
            });
        }
    }
};
