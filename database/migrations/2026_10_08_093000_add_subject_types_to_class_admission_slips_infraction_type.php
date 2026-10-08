<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds 'subject_absence' / 'subject_tardy' — a subject teacher's Absent/Tardy
     * with no homeroom record that day. Widening only, so safe under blue-green.
     */
    public function up(): void
    {
        DB::statement("
            ALTER TABLE class_admission_slips
            MODIFY COLUMN infraction_type ENUM('absence', 'tardy', 'cutting', 'cut_class', 'cutting_suspected', 'subject_absence', 'subject_tardy') NOT NULL
        ");
    }

    public function down(): void
    {
        DB::table('class_admission_slips')->whereIn('infraction_type', ['subject_absence', 'subject_tardy'])
            ->update(['infraction_type' => 'cutting']);

        DB::statement("
            ALTER TABLE class_admission_slips
            MODIFY COLUMN infraction_type ENUM('absence', 'tardy', 'cutting', 'cut_class', 'cutting_suspected') NOT NULL
        ");
    }
};
