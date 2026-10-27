<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Flag Ceremony / Flag Retreat absences and tardies now need a Class Admission Slip.
     * Additive + widening only (nullable/defaulted columns, enum gains values), so the old
     * blue code keeps working against the new schema during a deploy.
     */
    public function up(): void
    {
        Schema::table('homeroom_flag_attendance_records', function (Blueprint $table) {
            $table->enum('excused_status', ['n_a', 'excused', 'unexcused'])->default('n_a')->after('status');
            $table->foreignId('admission_slip_id')->nullable()->after('excused_status')
                ->constrained('class_admission_slips')->nullOnDelete();
        });

        DB::statement("
            ALTER TABLE class_admission_slips
            MODIFY COLUMN infraction_type ENUM('absence', 'tardy', 'cutting', 'cut_class', 'cutting_suspected', 'subject_absence', 'subject_tardy', 'flag_ceremony_absence', 'flag_ceremony_tardy', 'flag_retreat_absence', 'flag_retreat_tardy') NOT NULL
        ");
    }

    public function down(): void
    {
        DB::table('class_admission_slips')
            ->whereIn('infraction_type', ['flag_ceremony_absence', 'flag_ceremony_tardy', 'flag_retreat_absence', 'flag_retreat_tardy'])
            ->update(['infraction_type' => 'cutting']);

        DB::statement("
            ALTER TABLE class_admission_slips
            MODIFY COLUMN infraction_type ENUM('absence', 'tardy', 'cutting', 'cut_class', 'cutting_suspected', 'subject_absence', 'subject_tardy') NOT NULL
        ");

        Schema::table('homeroom_flag_attendance_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admission_slip_id');
            $table->dropColumn('excused_status');
        });
    }
};
