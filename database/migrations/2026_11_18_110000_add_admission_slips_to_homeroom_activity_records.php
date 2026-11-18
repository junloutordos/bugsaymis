<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activity absences now need a Class Admission Slip, like Flag absences do. Additive + widening only
     * (nullable/defaulted columns, one new enum value), so the old blue code keeps working during a deploy.
     * Activity attendance has no tardy status, so only `activity_absence` exists.
     */
    public function up(): void
    {
        Schema::table('homeroom_activity_records', function (Blueprint $table) {
            $table->enum('excused_status', ['n_a', 'excused', 'unexcused'])->default('n_a')->after('pm_status');
            $table->foreignId('admission_slip_id')->nullable()->after('excused_status')
                ->constrained('class_admission_slips')->nullOnDelete();
            $table->unsignedBigInteger('admission_slip_closure_id')->nullable()->after('admission_slip_id');
            $table->index('admission_slip_closure_id');
        });

        DB::statement("
            ALTER TABLE class_admission_slips
            MODIFY COLUMN infraction_type ENUM('absence', 'tardy', 'cutting', 'cut_class', 'cutting_suspected', 'subject_absence', 'subject_tardy', 'flag_ceremony_absence', 'flag_ceremony_tardy', 'flag_retreat_absence', 'flag_retreat_tardy', 'activity_absence') NOT NULL
        ");
    }

    public function down(): void
    {
        DB::table('class_admission_slips')->where('infraction_type', 'activity_absence')->update(['infraction_type' => 'absence']);

        DB::statement("
            ALTER TABLE class_admission_slips
            MODIFY COLUMN infraction_type ENUM('absence', 'tardy', 'cutting', 'cut_class', 'cutting_suspected', 'subject_absence', 'subject_tardy', 'flag_ceremony_absence', 'flag_ceremony_tardy', 'flag_retreat_absence', 'flag_retreat_tardy') NOT NULL
        ");

        Schema::table('homeroom_activity_records', function (Blueprint $table) {
            $table->dropIndex(['admission_slip_closure_id']);
            $table->dropColumn('admission_slip_closure_id');
            $table->dropConstrainedForeignId('admission_slip_id');
            $table->dropColumn('excused_status');
        });
    }
};
