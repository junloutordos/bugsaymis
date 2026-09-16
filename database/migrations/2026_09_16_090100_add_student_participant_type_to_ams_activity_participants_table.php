<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * Individually-added students (searched by name/ID number, not sourced from
 * a whole section) get their own ActivityParticipant roster row so they can
 * be listed/removed like any other participant, mirroring the existing
 * 'employee'/'section' rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE ams_activity_participants MODIFY COLUMN participant_type ENUM('section','employee','student') NOT NULL");
    }

    public function down(): void
    {
        DB::table('ams_activity_participants')->where('participant_type', 'student')->delete();
        DB::statement("ALTER TABLE ams_activity_participants MODIFY COLUMN participant_type ENUM('section','employee') NOT NULL");
    }
};
