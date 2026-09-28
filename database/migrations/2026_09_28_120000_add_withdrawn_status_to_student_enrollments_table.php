<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds 'withdrawn' as a student_enrollments.status value — for students
     * who were added to the system (e.g. via an approved enrollment
     * application) but never placed in a section and never continued
     * studying at PSHS-CRC, as distinct from 'dropped'/'transferred_out'.
     *
     * Additive/widening only — safe under blue-green. Old code already
     * treats any status other than 'enrolled' as inactive, so a 'withdrawn'
     * row displays correctly even under code that predates this migration;
     * old code just never writes the new value.
     */
    public function up(): void
    {
        DB::statement("
            ALTER TABLE student_enrollments
            MODIFY COLUMN status ENUM('enrolled', 'dropped', 'transferred_out', 'on_leave', 'completed', 'withdrawn') NOT NULL DEFAULT 'enrolled'
        ");
    }

    public function down(): void
    {
        DB::table('student_enrollments')->where('status', 'withdrawn')->update(['status' => 'dropped']);

        DB::statement("
            ALTER TABLE student_enrollments
            MODIFY COLUMN status ENUM('enrolled', 'dropped', 'transferred_out', 'on_leave', 'completed') NOT NULL DEFAULT 'enrolled'
        ");
    }
};
